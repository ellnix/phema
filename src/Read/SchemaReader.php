<?php

declare(strict_types=1);

namespace Phema\Read;

use Illuminate\Database\Connection;
use LogicException;
use Phema\Model\Column;
use Phema\Model\Database;
use Phema\Model\ForeignKey;
use Phema\Model\Index;
use Phema\Model\Problem;
use Phema\Model\Table;
use Phema\PdoParser;
use Phema\ServerNames;
use Phema\SessionSettings;
use RuntimeException;
use UnexpectedValueException;

/**
 * Builds the model of one database from what Laravel reports, corrected by the
 * engine's inspector.
 */
final class SchemaReader
{
    /**
     * @param  string  $migrationsTable  As configured in "database.migrations", without the connection prefix.
     */
    public function read(Connection $connection, Inspector $inspector, string $migrationsTable, ?ServerNames $names = null): Database
    {
        if (PdoParser::misreadsPrefix($connection)) {
            throw new RuntimeException('Before PHP 8.4, PDO rewrites a "?" or ":" in the table prefix, which could read another table.');
        }

        $names ??= new ServerNames($connection);

        return SessionSettings::reading($connection, fn (): Database => $this->readDatabase($connection, $inspector, $migrationsTable, $names));
    }

    private function readDatabase(Connection $connection, Inspector $inspector, string $migrationsTable, ServerNames $names): Database
    {
        $schema = $connection->getSchemaBuilder();
        [$current, $others] = $this->schemas($connection);
        $prefix = $connection->getTablePrefix();
        $extensionTables = (new ExtensionTables)->in($connection);

        $listed = [];
        $migrationsName = null;
        $unprefixed = 0;

        foreach ($schema->getTables($current) as $table) {
            if (in_array($table['schema_qualified_name'], $extensionTables, true)) {
                continue;
            }

            $name = $names->unprefixed($table['name'], $prefix);

            if ($name === null) {
                $unprefixed++;

                continue;
            }

            if ($names->same($name, $migrationsTable) || $names->same("{$current}.{$name}", $migrationsTable)) {
                $migrationsName = $name;
            } else {
                $listed[$name] = $table;
            }
        }

        $recordedIn = $migrationsTable;

        if ($migrationsName === null && $connection->getDriverName() === 'sqlsrv') {
            $recordedIn = $this->resolved($connection, $migrationsTable);
        }

        $problems = $this->otherSchemaProblems($names, $others, $extensionTables, $recordedIn);

        foreach ($inspector->problems($connection) as $problem) {
            $about = $problem->table ?? (in_array($problem->kind, ['table', 'partition', 'primary'], true) ? $problem->name : null);

            if ($migrationsName === null || $about !== $migrationsName) {
                $problems[] = $problem;
            }
        }

        $indexes = $inspector->indexes($connection);
        $columnFacts = $inspector->columnFacts($connection);
        $foreignKeyFacts = $inspector->foreignKeyFacts($connection);
        $tableFacts = $inspector->tableFacts($connection);
        $tables = [];
        $listing = new TableListing($connection, $names);

        $columns = [];
        $keyNames = [];
        $skipped = $migrationsName === null ? [] : [$migrationsName];

        foreach ($listed as $name => $table) {
            $name = (string) $name;

            if ($this->unreadable($connection, $name)) {
                $skipped[] = $name;
            } else {
                $columns[$name] = $this->columns($listing, $name, $columnFacts[$name] ?? [], $problems);
            }
        }

        foreach ($listed as $name => $table) {
            $name = (string) $name;
            $foreignKeys = [];

            if (isset($columns[$name])) {
                $reported = $this->reportedKeys($connection, $listing, $name, $columns);
                $keyNames[$name] = array_column($reported, 'name');
                $foreignKeys = $this->foreignKeys($names, $name, (string) $table['schema'], $reported, $indexes, $foreignKeyFacts[$name] ?? [], $problems);
            }

            $facts = $tableFacts[$name] ?? [];
            $comment = array_key_exists('comment', $facts) ? $facts['comment'] : $table['comment'];

            $tables[] = new Table(
                $name,
                $columns[$name] ?? [],
                $indexes[$name] ?? [],
                $foreignKeys,
                $comment === '' ? null : $comment,
                array_key_exists('engine', $facts) ? $facts['engine'] : $table['engine'],
                array_key_exists('collation', $facts) ? $facts['collation'] : $table['collation'],
            );
        }

        $columnNames = array_map(fn (array $of): array => array_column($of, 'name'), $columns);
        $tableNames = array_fill_keys(array_keys($listed), true);
        $this->assertRead('indexes', $indexes, $tableNames, $skipped);
        $this->assertRead('tableFacts', $tableFacts, $tableNames, $skipped);
        $this->assertRead('columnFacts', $columnFacts, $columnNames, $skipped);
        $this->assertRead('foreignKeyFacts', $foreignKeyFacts, $keyNames, $skipped);

        return new Database($tables, $this->migrations($connection, $migrationsTable), $problems, $unprefixed);
    }

    private function unreadable(Connection $connection, string $table): bool
    {
        // Laravel reads "a.b" as table "b" of schema "a", and puts names into its queries unescaped:
        // MySQL takes a backslash in one for an escape. The translator reports all of these.
        // Before PHP 8.4, PDO takes a backslash in a PostgreSQL query for an escape too, loses track of the
        // strings, and rewrites a "?" or ":name" in the table name, which then reads another table.
        return str_contains($table, '.') || str_contains($table, "'")
            || (str_contains($table, '\\') && (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)
                || ($connection->getDriverName() === 'pgsql' && strpbrk($table, '?:') !== false)));
    }

    /**
     * A finding for something that was not read would be lost without a word,
     * and one wrong name would lose every index of a table.
     *
     * @param  array<array-key, mixed>  $findings  By table name, then by column or key name.
     * @param  array<array-key, true|array<array-key, ?string>>  $read  The same, for what was read.
     * @param  list<string>  $skipped  Tables whose findings do not matter.
     */
    private function assertRead(string $method, array $findings, array $read, array $skipped): void
    {
        foreach ($findings as $table => $parts) {
            $table = (string) $table;

            if (in_array($table, $skipped, true)) {
                continue;
            }

            $known = $read[$table] ?? throw new LogicException("Inspector::{$method}() names the table [{$table}], which was not read.");

            if (! is_array($known) || ! is_array($parts)) {
                continue;
            }

            foreach (array_keys($parts) as $part) {
                if (! in_array((string) $part, $known, true)) {
                    throw new LogicException("Inspector::{$method}() names [{$table}.{$part}], which was not read.");
                }
            }
        }
    }

    /**
     * The current schema, and the others that the dump has to name tables of.
     *
     * @return array{string, list<string>}
     */
    private function schemas(Connection $connection): array
    {
        if ($connection->getDriverName() === 'sqlsrv') {
            return $this->sqlServerSchemas($connection);
        }

        if ($connection->getDriverName() !== 'pgsql') {
            return [
                $connection->getSchemaBuilder()->getCurrentSchemaName()
                    ?? throw new RuntimeException('The connection has no current schema.'),
                [],
            ];
        }

        // Not Laravel's getCurrentSchemaName(): it may name a schema that does not exist.
        $rows = $connection->selectFromWriteConnection('select unnest(current_schemas(false)) as name');
        $schemas = array_values(array_filter(array_column($rows, 'name'), is_string(...)));

        if ($schemas === []) {
            throw new RuntimeException('PostgreSQL has no current schema; check the search_path of the connection.');
        }

        // A search path may name pg_catalog, whose tables are the server's own.
        return [$schemas[0], array_values(array_diff(array_slice($schemas, 1), ['pg_catalog']))];
    }

    /**
     * The user's default schema, and every other schema that holds a table: Laravel's
     * wipe drops those too. Not Laravel's getCurrentSchemaName(), which is null for
     * a schema called like "db_app".
     *
     * @return array{string, list<string>}
     */
    private function sqlServerSchemas(Connection $connection): array
    {
        $current = $connection->scalar('select schema_name()', [], false);

        if (! is_string($current)) {
            throw new RuntimeException('The user has no current schema in this SQL Server database; check the default schema of the user.');
        }

        $rows = $connection->selectFromWriteConnection('select distinct schema_name(schema_id) as name from sys.tables '
            .'where is_ms_shipped = 0 and schema_id <> schema_id()');

        return [$current, array_values(array_filter(array_map(fn (mixed $row): mixed => ((array) $row)['name'] ?? null, $rows), is_string(...)))];
    }

    /**
     * SQL Server looks for an unqualified name in "dbo" after the user's own
     * schema, so Laravel may keep its migrations there.
     *
     * @return string The table with its schema, without the prefix; as given when there is none.
     */
    private function resolved(Connection $connection, string $table): string
    {
        $schema = $connection->scalar(
            "select object_schema_name(object_id(?, 'U'))", [$connection->getQueryGrammar()->wrapTable($table)], false,
        );

        return is_string($schema) && ! str_contains($table, '.') ? "{$schema}.{$table}" : $table;
    }

    /**
     * @param  list<string>  $schemas
     * @param  list<string>  $extensionTables
     * @return list<Problem>
     */
    private function otherSchemaProblems(ServerNames $names, array $schemas, array $extensionTables, string $migrationsTable): array
    {
        $connection = $names->connection;
        if ($schemas === []) {
            return [];
        }

        $prefix = $connection->getTablePrefix();
        $problems = [];

        foreach ($connection->getSchemaBuilder()->getTables($schemas) as $table) {
            $unprefixed = $names->unprefixed($table['name'], $prefix) ?? $table['name'];

            if (in_array($table['schema_qualified_name'], $extensionTables, true)
                || $names->same("{$table['schema']}.{$unprefixed}", $migrationsTable)) {
                continue;
            }

            $problems[] = new Problem('table', null, $table['schema_qualified_name'], $connection->getDriverName() === 'sqlsrv'
                ? 'is in another schema'
                : 'is in another schema of the search_path');
        }

        return $problems;
    }

    /**
     * @param  array<string, array{type?: string, default?: ?string, defaultIsExpression?: bool, autoIncrement?: bool, generated?: ?string, stored?: bool, identity?: 'always'|'by default'|null, collation?: ?string, srid?: ?int, onUpdate?: ?string, invisible?: bool, enum?: ?list<string>}>  $facts
     * @param  list<Problem>  $problems
     * @return list<Column>
     */
    private function columns(TableListing $listing, string $table, array $facts, array &$problems): array
    {
        $columns = [];

        foreach ($listing->columns($table) as $column) {
            $name = $column['name'];
            $fact = $facts[$name] ?? [];
            $generation = $column['generation'];

            // Laravel reports SQL, in which now() and 'now()' cannot be told apart.
            if ($column['default'] !== null && ! (array_key_exists('default', $fact) && array_key_exists('defaultIsExpression', $fact))) {
                throw new LogicException("Inspector::columnFacts() lacks the default of [{$table}.{$name}].");
            }
            $generated = array_key_exists('generated', $fact) ? $fact['generated'] : ($generation['expression'] ?? null);

            if ($generation !== null && $generated === null) {
                $problems[] = new Problem('column', $table, $name, 'is generated by an expression that cannot be read');
            } elseif ($generation !== null && ! in_array($generation['type'], ['stored', 'virtual'], true) && ! isset($fact['stored'])) {
                $problems[] = new Problem('column', $table, $name, 'is generated, and whether it is stored cannot be read');
            }

            $columns[] = new Column(
                name: $name,
                type: $fact['type'] ?? $column['type'],
                nullable: $column['nullable'],
                default: $fact['default'] ?? null,
                defaultIsExpression: $fact['defaultIsExpression'] ?? false,
                autoIncrement: $fact['autoIncrement'] ?? $column['auto_increment'],
                identity: $fact['identity'] ?? null,
                collation: array_key_exists('collation', $fact) ? $fact['collation'] : $column['collation'],
                comment: $column['comment'] === '' ? null : $column['comment'],
                generated: $generated,
                stored: $fact['stored'] ?? ($generation['type'] ?? null) === 'stored',
                onUpdate: $fact['onUpdate'] ?? null,
                invisible: $fact['invisible'] ?? false,
                srid: $fact['srid'] ?? null,
                enum: $fact['enum'] ?? null,
            );
        }

        return $columns;
    }

    /**
     * Laravel's keys, with the names spelled as declared. SQLite keeps the
     * case written in "references Users(ID)" and ignores it.
     *
     * @param  array<array-key, list<Column>>  $columns  Of every table that was read.
     * @return list<array{name: ?string, columns: list<string>, foreign_schema: ?string, foreign_table: string, foreign_columns: list<string>, on_update: ?string, on_delete: ?string}>
     */
    private function reportedKeys(Connection $connection, TableListing $listing, string $table, array $columns): array
    {
        $keys = $listing->foreignKeys($table);
        $sqlite = $connection->getDriverName() === 'sqlite';
        $prefix = $connection->getTablePrefix();
        $tables = array_map(fn (int|string $name): string => $prefix.$name, array_keys($columns));
        $reported = [];

        foreach ($keys as $key) {
            if ($sqlite) {
                $key['foreign_table'] = $this->spelled($key['foreign_table'], $tables);
                $target = $columns[substr($key['foreign_table'], strlen($prefix))] ?? [];
                $key['columns'] = $this->spelledColumns($key['columns'], $columns[$table] ?? []);
                $key['foreign_columns'] = $this->spelledColumns($key['foreign_columns'], $target);
            }

            $reported[] = $key;
        }

        return $reported;
    }

    /**
     * @param  list<string>  $names
     * @param  list<Column>  $columns
     * @return list<string>
     */
    private function spelledColumns(array $names, array $columns): array
    {
        $declared = array_map(fn (Column $column): string => $column->name, $columns);

        return array_map(fn (string $name): string => $this->spelled($name, $declared), $names);
    }

    /**
     * @param  list<string>  $declared
     */
    private function spelled(string $name, array $declared): string
    {
        foreach ($declared as $candidate) {
            if (strcasecmp($candidate, $name) === 0) {
                return $candidate;
            }
        }

        return $name;
    }

    /**
     * Keys that leave the tables Phema reads are reported and left out.
     *
     * @param  string  $current  The schema as the server spells it, which may differ from the config in case.
     * @param  list<array{name: ?string, columns: list<string>, foreign_schema: ?string, foreign_table: string, foreign_columns: list<string>, on_update: ?string, on_delete: ?string}>  $keys
     * @param  array<string, list<Index>>  $indexes
     * @param  array<string, array{onUpdate?: 'cascade'|'restrict'|'set null'|'set default'|'no action'|null, onDelete?: 'cascade'|'restrict'|'set null'|'set default'|'no action'|null, deferrable?: 'immediate'|'deferred'|null, notValid?: bool}>  $facts
     * @param  list<Problem>  $problems
     * @return list<ForeignKey>
     */
    private function foreignKeys(ServerNames $names, string $table, string $current, array $keys, array $indexes, array $facts, array &$problems): array
    {
        $prefix = $names->connection->getTablePrefix();
        $foreignKeys = [];
        $reported = [];

        foreach ($keys as $key) {
            $name = $key['name'];
            $references = $key['foreign_columns'];
            $target = $names->unprefixed($key['foreign_table'], $prefix);
            $reason = null;

            if ($key['foreign_schema'] !== $current) {
                $reason = 'references a table in another schema';
            } elseif ($target === null) {
                $reason = 'references a table without the connection prefix';
            } elseif (in_array('', $references, true)) {
                // SQLite's "references users", which means the primary key.
                $references = $this->primaryKey($indexes[$target] ?? []);

                if (count($references) !== count($key['columns'])) {
                    $reason = "references no columns, and {$target} has no primary key that matches";
                }
            }

            if ($reason !== null || $target === null) {
                // The qualified target keeps these apart from the keys that stay in the model.
                // As declared: a key that names no columns has none here either.
                $columns = implode(',', $key['foreign_columns']);
                $identifier = $name ?? implode(',', $key['columns']).">{$key['foreign_schema']}.{$key['foreign_table']}"
                    .($columns === '' ? '' : ".{$columns}");
                $count = $reported[$identifier] = ($reported[$identifier] ?? 0) + 1;
                $problems[] = new Problem('foreign', $table, $count > 1 ? "{$identifier}#{$count}" : $identifier, $reason);

                continue;
            }

            $fact = $name === null ? [] : $facts[$name] ?? [];

            $foreignKeys[] = new ForeignKey(
                name: $name,
                columns: $key['columns'],
                table: $target,
                references: $references,
                onUpdate: array_key_exists('onUpdate', $fact) ? $fact['onUpdate'] : $this->action($key['on_update']),
                onDelete: array_key_exists('onDelete', $fact) ? $fact['onDelete'] : $this->action($key['on_delete']),
                deferrable: $fact['deferrable'] ?? null,
                notValid: $fact['notValid'] ?? false,
            );
        }

        return $foreignKeys;
    }

    /**
     * @param  list<Index>  $indexes
     * @return list<string>
     */
    private function primaryKey(array $indexes): array
    {
        foreach ($indexes as $index) {
            if ($index->kind === 'primary') {
                return $index->columns;
            }
        }

        return [];
    }

    /**
     * @return 'cascade'|'restrict'|'set null'|'set default'|null
     */
    private function action(?string $action): ?string
    {
        return match ($action) {
            'no action' => null,
            'cascade', 'restrict', 'set null', 'set default' => $action,
            default => throw new UnexpectedValueException("Unknown foreign key action [{$action}]."),
        };
    }

    /**
     * @return list<string> In no order that means anything: the translator sorts them.
     */
    private function migrations(Connection $connection, string $table): array
    {
        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return [];
        }

        $names = $connection->table($table)->useWritePdo()->pluck('migration')->all();

        return array_values(array_filter($names, is_string(...)));
    }
}
