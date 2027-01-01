<?php

declare(strict_types=1);

namespace Phema\Console;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Phema\Read\ExtensionTables;
use Phema\ServerNames;
use Throwable;

/**
 * What db:wipe is about to drop, so that it can be said truthfully first and
 * checked afterwards: Laravel reports success for more than it does.
 */
final readonly class WipeTarget
{
    public function __construct(
        public Connection $connection,
        private string $name,
    ) {}

    /**
     * The connection db:wipe picks, which is its "direct" endpoint if there is one.
     */
    public static function of(DatabaseManager $databases, string $name): self
    {
        $connection = $databases->connection($name);

        if ($connection->getDriverName() === 'pgsql' && ! str_contains($name, '::') && ! empty($connection->getConfig('direct'))) {
            try {
                $connection = $databases->connection($name.'::direct');
            } catch (InvalidArgumentException) {
                // Laravel 12 has no direct endpoints and ignores the setting.
            }
        }

        return new self($connection, $name);
    }

    /**
     * Why a SQLite setting cannot be wiped safely, knowable without connecting.
     */
    public function unsafePath(string $basePath): ?string
    {
        $database = $this->connection->getDatabaseName();

        if ($this->connection->getDriverName() !== 'sqlite' || $database === ':memory:' || str_contains($database, 'mode=memory')) {
            return null;
        }

        if (str_starts_with($database, 'file:')) {
            return "Laravel cannot empty the SQLite URI [{$database}]. Configure a plain path.";
        }

        // Laravel opens a relative path here or under the application, but empties it here.
        if (preg_match('/^(?:[A-Za-z]:)?[\\\\\/]/', $database) !== 1 && realpath((string) getcwd()) !== realpath($basePath)) {
            return "The SQLite path [{$database}] is relative. Run this from [{$basePath}] or configure an absolute path.";
        }

        return null;
    }

    /**
     * The database as the server names it, or the file as SQLite opened it;
     * null when it cannot be asked, as when it does not exist yet.
     */
    public function database(): ?string
    {
        try {
            if ($this->connection->getDriverName() === 'sqlite') {
                foreach ($this->connection->select('pragma database_list', [], false) as $row) {
                    $row = (array) $row;

                    if ($row['name'] === 'main') {
                        return is_string($row['file']) && $row['file'] !== '' ? $row['file'] : $this->connection->getDatabaseName();
                    }
                }

                return null;
            }

            $database = $this->connection->scalar(match ($this->connection->getDriverName()) {
                'pgsql' => 'select current_database()',
                'sqlsrv' => 'select db_name()',
                default => 'select database()',
            }, [], false);

            return is_string($database) ? $database : null;
        } catch (QueryException) {
            return null;
        }
    }

    /**
     * The configured host and port of the endpoint in use, or "" for none.
     */
    public function endpoint(): string
    {
        $config = (array) $this->connection->getConfig();
        [$base, $type] = explode('::', (string) $this->connection->getNameWithReadWriteType(), 2) + [1 => null];

        if ($type !== null) {
            $override = (array) config("database.connections.{$base}.{$type}");
            $config = array_replace($config, (array) ($override[0] ?? $override));
        }

        $socket = $config['unix_socket'] ?? null;

        if (is_string($socket) && $socket !== '') {
            return $socket;
        }

        $hosts = array_filter((array) ($config['host'] ?? []), is_string(...));
        $port = $config['port'] ?? null;

        return implode(', ', $hosts).($hosts !== [] && (is_int($port) || is_string($port)) ? ":{$port}" : '');
    }

    /**
     * The schema the server puts new tables into; only PostgreSQL and SQL
     * Server have one.
     */
    public function schema(): ?string
    {
        $query = match ($this->connection->getDriverName()) {
            'pgsql' => 'select current_schema()',
            'sqlsrv' => 'select schema_name()',
            default => null,
        };

        if ($query === null) {
            return null;
        }

        $schema = $this->connection->scalar($query, [], false);

        return is_string($schema) ? $schema : null;
    }

    /**
     * Why the wipe would not empty what is loaded into next.
     */
    public function mismatch(self $loads): ?string
    {
        $database = $this->database();

        if ($database === null) {
            return "Phema could not ask the [{$this->name}] connection which database it uses.";
        }

        if ([$database, $this->schema(), $this->endpoint()] !== [$loads->database(), $loads->schema(), $loads->endpoint()]) {
            return "db:wipe and the load would use different databases on the [{$this->name}] connection.";
        }

        $configured = $this->connection->getDatabaseName();

        // Laravel drops the MySQL tables of the configured name, wherever the endpoint leads.
        if (in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true) && strcasecmp($configured, $database) !== 0
            // strcasecmp() knows only ASCII.
            && ! (new ServerNames($this->connection))->same($configured, $database)) {
            return "The [{$this->name}] connection is configured for [{$configured}] but connected to [{$database}].";
        }

        // An ODBC data source, for one, can lead to another database than the one named.
        if ($this->connection->getDriverName() === 'sqlsrv' && ! $this->isCurrentSqlServerDatabase($configured)) {
            return "The [{$this->name}] connection is configured for [{$configured}] but connected to [{$database}].";
        }

        // Likewise the PostgreSQL schemas of the configured search_path, whatever the server's is.
        $schema = $this->schema();

        if ($this->connection->getDriverName() === 'pgsql' && $schema !== null && ! in_array($schema, $this->schemas(), true)) {
            return "Tables would be loaded into the schema [{$schema}], which db:wipe does not empty: set \"search_path\" "
                ."on the [{$this->name}] connection.";
        }

        return null;
    }

    /** By the server's own rules, which need not tell capitals apart. */
    private function isCurrentSqlServerDatabase(string $name): bool
    {
        $quoted = str_replace("'", "''", $name);

        return in_array($this->connection->scalar("select iif(db_id(N'{$quoted}') = db_id(), 1, 0)", [], false), [1, '1'], true);
    }

    /**
     * Why a SQLite file cannot be emptied now. Truncating it under another
     * connection, or beside a WAL file, can leave or bring back the old tables,
     * so WAL is turned off first, which only works for the sole user. The
     * exclusive lock finds a writer outside WAL, and is let go for db:wipe.
     */
    public function claim(): ?string
    {
        if (! $this->isSqliteFile()) {
            return null;
        }

        $wal = $this->usesWal();

        try {
            if ($wal && $this->connection->scalar('pragma journal_mode = delete', [], false) === 'wal') {
                return 'The SQLite database is in use.';
            }

            $this->connection->unprepared('begin exclusive');
            $this->connection->unprepared('rollback');
        } catch (Throwable $error) {
            if ($wal) {
                $this->restoreWal();
            }

            return 'The SQLite database cannot be emptied safely: '.($error->getPrevious()?->getMessage() ?? $error->getMessage());
        }

        return null;
    }

    public function usesWal(): bool
    {
        try {
            return $this->isSqliteFile() && $this->connection->scalar('pragma journal_mode', [], false) === 'wal';
        } catch (Throwable) {
            // claim() then fails on the same file and says why.
            return false;
        }
    }

    /**
     * False when the file could not be put back into WAL mode.
     */
    public function restoreWal(): bool
    {
        try {
            return $this->connection->scalar('pragma journal_mode = wal', [], false) === 'wal';
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return list<string> What will be dropped, one kind each.
     */
    public function scope(bool $views, bool $types): array
    {
        return match ($this->connection->getDriverName()) {
            // Laravel empties the file of a SQLite database.
            'sqlite' => $this->isSqliteFile()
                ? ['everything in the database file: tables, views and triggers']
                : ['every table and trigger', ...($views ? ['every view'] : [])],
            'pgsql' => [
                sprintf(
                    'every table in the search_path [%s], and whatever depends on one; not [%s]',
                    implode(', ', $this->schemas()),
                    implode(', ', $this->kept()),
                ),
                ...($views ? ['every view there, but no materialized view'] : []),
                ...($types ? ['every type and domain there'] : []),
            ],
            // sysdiagrams too, which Laravel does not list but does drop.
            'sqlsrv' => ['every table in every schema', ...($views ? ['every view there'] : [])],
            default => ['every table', ...($views ? ['every view'] : [])],
        };
    }

    /**
     * What should be gone and is not.
     *
     * @return list<string>
     */
    public function leftovers(bool $views, ExtensionTables $extensionTables): array
    {
        // Extensions such as PostGIS own views that no wipe can drop.
        $views = ($views || $this->isSqliteFile()) && $this->connection->getDriverName() !== 'pgsql';

        return [...$this->tables($extensionTables), ...($views ? $this->views($extensionTables) : [])];
    }

    /**
     * What there is now that a wipe with these options would drop.
     *
     * @return array{tables: list<string>, views: list<string>, types: list<string>}
     */
    public function contents(bool $views, bool $types, ExtensionTables $extensionTables): array
    {
        $found = [];

        if ($types && $this->connection->getDriverName() === 'pgsql') {
            // Array and multirange types come and go with another, and db:wipe skips them.
            foreach ($this->connection->getSchemaBuilder()->getTypes($this->schemas()) as $type) {
                if (! $type['implicit']) {
                    $found[] = $type['schema_qualified_name'];
                }
            }
        }

        return [
            'tables' => $this->tables($extensionTables),
            // A SQLite file is emptied, and a database in memory ends with its connection.
            'views' => $views || $this->connection->getDriverName() === 'sqlite' ? $this->views($extensionTables) : [],
            'types' => $found,
        ];
    }

    /**
     * @return list<string> Those db:wipe drops.
     */
    private function tables(ExtensionTables $extensionTables): array
    {
        $allowed = [...$extensionTables->in($this->connection), ...$this->kept(), ...$this->keptForLedger()];
        $tables = [];

        foreach ($this->connection->getSchemaBuilder()->getTables($this->wipedSchemas()) as $table) {
            if (array_intersect([$table['name'], $table['schema_qualified_name']], $allowed) === []) {
                $tables[] = $table['schema_qualified_name'];
            }
        }

        return $tables;
    }

    /**
     * @return list<string> Those no extension owns.
     */
    private function views(ExtensionTables $extensionTables): array
    {
        $views = array_column($this->connection->getSchemaBuilder()->getViews($this->wipedSchemas()), 'schema_qualified_name');

        return array_values(array_diff($views, $extensionTables->views($this->connection), $this->keptForLedger()));
    }

    /**
     * @return list<string> What SQL Server keeps of dropped ledger tables.
     */
    private function keptForLedger(): array
    {
        return $this->connection->getDriverName() === 'sqlsrv' ? (new SqlServerWipe($this->connection))->keptForLedger() : [];
    }

    /**
     * @return string|list<string>|null The schema or schemas db:wipe empties.
     */
    private function wipedSchemas(): string|array|null
    {
        return match ($this->connection->getDriverName()) {
            'sqlite' => 'main',
            'pgsql' => $this->schemas(),
            'mysql', 'mariadb' => $this->connection->getDatabaseName(),
            default => null,
        };
    }

    private function isSqliteFile(): bool
    {
        $database = $this->connection->getDatabaseName();

        return $this->connection->getDriverName() === 'sqlite'
            && $database !== ':memory:' && ! str_contains($database, 'mode=memory');
    }

    /**
     * @return list<string>
     */
    private function schemas(): array
    {
        return array_values(array_filter($this->connection->getSchemaBuilder()->getCurrentSchemaListing() ?? [], is_string(...)));
    }

    /**
     * The tables db:wipe leaves alone, which only PostgreSQL has.
     *
     * @return list<string>
     */
    private function kept(): array
    {
        if ($this->connection->getDriverName() !== 'pgsql') {
            return [];
        }

        return array_values(array_filter((array) ($this->connection->getConfig('dont_drop') ?? ['spatial_ref_sys']), is_string(...)));
    }
}
