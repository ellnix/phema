<?php

declare(strict_types=1);

namespace Phema\Read;

use Illuminate\Database\Connection;
use Phema\Model\Column;
use Phema\Model\Database;
use Phema\Model\ForeignKey;
use Phema\Model\Index;
use Phema\Model\Problem;
use Phema\Model\Table;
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
    public function read(Connection $connection, Inspector $inspector, string $migrationsTable): Database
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

            if (! str_starts_with($table['name'], $prefix)) {
                $unprefixed++;

                continue;
            }

            $name = substr($table['name'], strlen($prefix));

            if ($name === $migrationsTable || "{$current}.{$name}" === $migrationsTable) {
                $migrationsName = $name;
            } else {
                $listed[$name] = $table;
            }
        }

        $problems = $this->otherSchemaProblems($connection, $others, $extensionTables, $migrationsTable);

        foreach ($inspector->problems($connection) as $problem) {
            $about = $problem->table ?? (in_array($problem->kind, ['table', 'partition'], true) ? $problem->name : null);

            if ($migrationsName === null || $about !== $migrationsName) {
                $problems[] = $problem;
            }
        }

        $indexes = $inspector->indexes($connection);
        $columnFacts = $inspector->columnFacts($connection);
        $foreignKeyFacts = $inspector->foreignKeyFacts($connection);
        $tableFacts = $inspector->tableFacts($connection);
        $tables = [];

        foreach ($listed as $name => $table) {
            $name = (string) $name;
            $columns = [];
            $foreignKeys = [];

            // Laravel would read "a.b" as table "b" of schema "a". The translator rejects the name anyway.
            if (! str_contains($name, '.')) {
                $columns = $this->columns($connection, $name, $columnFacts[$name] ?? [], $problems);
                $foreignKeys = $this->foreignKeys($connection, $name, $current, $indexes, $foreignKeyFacts[$name] ?? [], $problems);
            }

            $facts = $tableFacts[$name] ?? [];
            $comment = array_key_exists('comment', $facts) ? $facts['comment'] : $table['comment'];

            $tables[] = new Table(
                $name,
                $columns,
                $indexes[$name] ?? [],
                $foreignKeys,
                $comment === '' ? null : $comment,
                array_key_exists('engine', $facts) ? $facts['engine'] : $table['engine'],
                array_key_exists('collation', $facts) ? $facts['collation'] : $table['collation'],
            );
        }

        return new Database($tables, $this->migrations($connection, $migrationsTable), $problems, $unprefixed);
    }

    /**
     * The current schema, and on PostgreSQL the rest of the search path.
     *
     * @return array{string, list<string>}
     */
    private function schemas(Connection $connection): array
    {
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

        return [$schemas[0], array_slice($schemas, 1)];
    }

    /**
     * @param  list<string>  $schemas
     * @param  list<string>  $extensionTables
     * @return list<Problem>
     */
    private function otherSchemaProblems(Connection $connection, array $schemas, array $extensionTables, string $migrationsTable): array
    {
        if ($schemas === []) {
            return [];
        }

        $prefix = $connection->getTablePrefix();
        $problems = [];

        foreach ($connection->getSchemaBuilder()->getTables($schemas) as $table) {
            $unprefixed = str_starts_with($table['name'], $prefix) ? substr($table['name'], strlen($prefix)) : $table['name'];

            if (in_array($table['schema_qualified_name'], $extensionTables, true)
                || "{$table['schema']}.{$unprefixed}" === $migrationsTable) {
                continue;
            }

            $problems[] = new Problem('table', null, $table['schema_qualified_name'], 'is in another schema of the search_path');
        }

        return $problems;
    }

    /**
     * @param  array<string, array{type?: string, default?: ?string, defaultIsExpression?: bool, autoIncrement?: bool, generated?: ?string, stored?: bool, identity?: 'always'|'by default'|null, collation?: ?string, srid?: ?int, onUpdate?: ?string, invisible?: bool, enum?: ?list<string>}>  $facts
     * @param  list<Problem>  $problems
     * @return list<Column>
     */
    private function columns(Connection $connection, string $table, array $facts, array &$problems): array
    {
        $columns = [];

        foreach ($connection->getSchemaBuilder()->getColumns($table) as $column) {
            $name = $column['name'];
            $fact = $facts[$name] ?? [];
            $generation = $column['generation'];
            $default = is_scalar($column['default']) ? (string) $column['default'] : null;
            $generated = array_key_exists('generated', $fact) ? $fact['generated'] : ($generation['expression'] ?? null);

            if ($generation !== null && $generated === null) {
                $problems[] = new Problem('column', $table, $name, 'is generated by an expression that cannot be read');
            }

            $columns[] = new Column(
                name: $name,
                type: $fact['type'] ?? $column['type'],
                nullable: $column['nullable'],
                default: array_key_exists('default', $fact) ? $fact['default'] : $default,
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
     * Keys that leave the tables Phema reads are reported and left out.
     *
     * @param  array<string, list<Index>>  $indexes
     * @param  array<string, array{onUpdate?: 'cascade'|'restrict'|'set null'|'set default'|'no action'|null, onDelete?: 'cascade'|'restrict'|'set null'|'set default'|'no action'|null, deferrable?: 'immediate'|'deferred'|null, notValid?: bool}>  $facts
     * @param  list<Problem>  $problems
     * @return list<ForeignKey>
     */
    private function foreignKeys(Connection $connection, string $table, string $current, array $indexes, array $facts, array &$problems): array
    {
        $prefix = $connection->getTablePrefix();
        $foreignKeys = [];
        $reported = [];

        foreach ($connection->getSchemaBuilder()->getForeignKeys($table) as $key) {
            $name = $key['name'];
            $references = $key['foreign_columns'];
            $target = substr($key['foreign_table'], strlen($prefix));
            $reason = null;

            if ($key['foreign_schema'] !== $current) {
                $reason = 'references a table in another schema';
            } elseif (! str_starts_with($key['foreign_table'], $prefix)) {
                $reason = 'references a table without the connection prefix';
            } elseif (in_array('', $references, true)) {
                // SQLite's "references users", which means the primary key.
                $references = $this->primaryKey($indexes[$target] ?? []);

                if (count($references) !== count($key['columns'])) {
                    $reason = "references no columns, and {$target} has no primary key that matches";
                }
            }

            if ($reason !== null) {
                // The qualified target keeps these apart from the keys that stay in the model.
                $columns = implode(',', $references);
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
     * @return list<string> In the order Laravel records them.
     */
    private function migrations(Connection $connection, string $table): array
    {
        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return [];
        }

        $names = $connection->table($table)->useWritePdo()
            ->orderBy('batch')->orderBy('migration')
            ->pluck('migration')->all();

        return array_values(array_filter($names, is_string(...)));
    }
}
