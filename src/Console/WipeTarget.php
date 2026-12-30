<?php

declare(strict_types=1);

namespace Phema\Console;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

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
     * The schema the server puts new tables into; only PostgreSQL has one.
     */
    public function schema(): ?string
    {
        if ($this->connection->getDriverName() !== 'pgsql') {
            return null;
        }

        $schema = $this->connection->scalar('select current_schema()', [], false);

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
        if (in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true) && strcasecmp($configured, $database) !== 0) {
            return "The [{$this->name}] connection is configured for [{$configured}] but connected to [{$database}].";
        }

        // Likewise the PostgreSQL schemas of the configured search_path, whatever the server's is.
        $schema = $this->schema();

        if ($schema !== null && ! in_array($schema, $this->schemas(), true)) {
            return "Tables would be loaded into the schema [{$schema}], which db:wipe does not empty: set \"search_path\" "
                ."on the [{$this->name}] connection.";
        }

        return null;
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
                    'every table in the search_path [%s], and whatever depends on one',
                    implode(', ', $this->schemas()),
                ),
                ...($views ? ['every view there'] : []),
                ...($types ? ['every type and domain there'] : []),
            ],
            default => ['every table', ...($views ? ['every view'] : [])],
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
}
