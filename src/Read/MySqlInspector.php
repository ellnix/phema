<?php

declare(strict_types=1);

namespace Phema\Read;

use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use LogicException;
use Phema\Model\Index;
use Phema\Model\Problem;
use RuntimeException;
use UnexpectedValueException;

/**
 * Reads MySQL and MariaDB catalogs. What a server reports depends on the server,
 * so it is asked with isMaria(), never read from the driver name.
 *
 * @phpstan-type Row array<string, mixed>
 * @phpstan-type ColumnRow array{table: string, name: string, type: string, dataType: string, charset: ?string,
 *     collation: ?string, default: ?string, expression: bool, generated: ?string, stored: bool, autoIncrement: bool,
 *     onUpdate: ?string, invisible: bool, srid: ?int, enum: ?list<string>, comment: string, unknown: string, period: bool}
 */
final class MySqlInspector implements Inspector
{
    /** Character sets the catalog, which is utf8mb3, cannot show completely. */
    private const array BEYOND_UTF8MB3 = ['utf8mb4', 'utf16', 'utf16le', 'utf32'];

    private const string QUOTED = "/^'(?:[^'\\\\]|''|\\\\.)*'$/s";

    public function indexes(Connection $connection): array
    {
        return $this->readIndexes($this->mysql($connection))[0];
    }

    public function columnFacts(Connection $connection): array
    {
        $connection = $this->mysql($connection);
        $tables = $this->baseTables($connection);
        $columns = $this->columns($connection, $tables);
        $json = $this->jsonColumns($columns, $this->checks($connection, $tables));
        $facts = [];
        $unsure = [];

        foreach ($columns as $column) {
            ['table' => $table, 'name' => $name] = $column;
            $isJson = isset($json[$table][$name]);
            // JSON brings utf8mb4_bin with it; anything else gets the table's collation anyway.
            $implied = $isJson ? 'utf8mb4_bin' : $this->nullableText($tables[$table], 'collation');

            $facts[$table][$name] = [
                ...($isJson ? ['type' => 'json'] : []),
                'default' => $column['default'],
                'defaultIsExpression' => $column['expression'],
                'autoIncrement' => $column['autoIncrement'],
                'generated' => $column['generated'],
                'stored' => $column['stored'],
                'collation' => $column['collation'] === $implied ? null : $column['collation'],
                'srid' => $column['srid'],
                'onUpdate' => $column['onUpdate'],
                'invisible' => $column['invisible'],
                'enum' => $column['enum'],
            ];

            if (! $column['expression'] && $column['default'] !== null && str_contains($column['default'], '?')
                && in_array($column['charset'], self::BEYOND_UTF8MB3, true)) {
                $unsure[$table][] = $name;
            }
        }

        foreach ($unsure as $table => $names) {
            foreach ($this->storedDefaults($connection, (string) $table, $names) as $name => $default) {
                $facts[$table][$name]['default'] = $default;
            }
        }

        return $facts;
    }

    public function foreignKeyFacts(Connection $connection): array
    {
        $connection = $this->mysql($connection);
        $facts = [];

        foreach ($this->foreignKeys($connection, $this->baseTables($connection)) as $row) {
            $facts[$this->text($row, 'table_name')][$this->text($row, 'name')] = [
                'onUpdate' => $this->action($this->text($row, 'update_rule'), $connection->isMaria()),
                'onDelete' => $this->action($this->text($row, 'delete_rule'), $connection->isMaria()),
            ];
        }

        return $facts;
    }

    public function tableFacts(Connection $connection): array
    {
        $connection = $this->mysql($connection);
        [$engine, $collation] = $this->loadedDefaults($connection);
        $facts = [];

        foreach ($this->baseTables($connection) as $table => $row) {
            $ownEngine = $this->text($row, 'engine');
            $ownCollation = $this->text($row, 'collation');
            $facts[$table] = [
                'comment' => $this->text($row, 'comment'),
                'engine' => strcasecmp($ownEngine, $engine) === 0 ? null : $ownEngine,
                'collation' => $ownCollation === $collation ? null : $ownCollation,
            ];
        }

        return $facts;
    }

    public function problems(Connection $connection): array
    {
        $connection = $this->mysql($connection);
        $tables = $this->baseTables($connection);

        return [
            ...$this->readIndexes($connection)[1],
            ...$this->columnProblems($connection, $tables),
            ...$this->tableProblems($connection),
            ...$this->constraintProblems($connection, $tables),
            ...$this->foreignKeyProblems($connection, $tables),
            ...$this->partitionProblems($connection, $tables),
            ...$this->attributeProblems($connection, $tables),
            ...$this->objectProblems($connection),
        ];
    }

    /**
     * @return array{array<string, list<Index>>, list<Problem>}
     */
    private function readIndexes(MySqlConnection $connection): array
    {
        $tables = $this->baseTables($connection);
        $extra = $connection->isMaria() ? 'ignored' : 'is_visible as visible, expression';
        $rows = $this->inTables($connection, $tables, $this->select($connection,
            'select table_name as table_name, index_name as name, non_unique as non_unique, column_name as column_name, '
            ."collation as direction, sub_part as prefix, index_type as type, {$extra} from information_schema.statistics "
            .'where table_schema = ? order by table_name, index_name, seq_in_index'));
        $groups = [];

        foreach ($rows as $row) {
            $groups[$this->text($row, 'table_name')][$this->text($row, 'name')][] = $row;
        }

        $indexes = [];
        $problems = [];
        $definitions = [];

        foreach ($groups as $table => $byName) {
            $table = (string) $table;
            // MEMORY is the one engine whose indexes are hashes unless asked otherwise.
            $default = strcasecmp($this->text($tables[$table], 'engine'), 'MEMORY') === 0 ? 'HASH' : 'BTREE';

            foreach ($byName as $name => $parts) {
                $name = (string) $name;
                $type = $this->text($parts[0], 'type');
                $primary = $name === 'PRIMARY';
                $kind = match (true) {
                    $type === 'FULLTEXT' => 'fulltext',
                    $type === 'SPATIAL' => 'spatial',
                    $type === 'VECTOR' => 'vector',
                    $primary => 'primary',
                    $this->integer($parts[0], 'non_unique') === 0 => 'unique',
                    default => 'index',
                };
                $reason = in_array($type, ['BTREE', 'HASH', 'FULLTEXT', 'SPATIAL', 'VECTOR'], true)
                    ? null
                    : "has the index type {$type}, which the schema builder cannot express";

                foreach ($parts as $part) {
                    $reason ??= $this->partProblem($part, $type, $connection->isMaria());
                }

                if ($reason === null && ($type === 'FULLTEXT' || $type === 'VECTOR')) {
                    $definitions[$table] ??= $this->definition($connection, $table);
                    $reason = $this->definitionProblem($definitions[$table], $name, $this->text($parts[0], 'column_name'), $type);
                }

                if ($reason !== null) {
                    $problems[] = $primary
                        ? new Problem('primary', null, $table, $reason)
                        : new Problem('index', $table, $name, $reason);

                    continue;
                }

                $indexes[$table][] = new Index(
                    name: $primary ? 'primary' : $name,
                    columns: array_map(fn (array $part): string => $this->text($part, 'column_name'), $parts),
                    kind: $kind,
                    algorithm: in_array($type, ['BTREE', 'HASH'], true) && $type !== $default ? strtolower($type) : null,
                    language: null,
                    nullsNotDistinct: false,
                    deferrable: null,
                );
            }
        }

        return [$indexes, $problems];
    }

    /**
     * @param  Row  $part
     */
    private function partProblem(array $part, string $type, bool $maria): ?string
    {
        $direction = $this->nullableText($part, 'direction');

        return match (true) {
            ! $maria && $this->nullableText($part, 'expression') !== null => 'uses an expression, which the schema builder cannot express',
            $this->nullableText($part, 'column_name') === null => 'has a part without a column',
            // A spatial index always reports a prefix of 32 bytes.
            $type !== 'SPATIAL' && ($part['prefix'] ?? null) !== null => 'uses a column prefix, which the schema builder cannot express',
            $direction === 'D' => 'uses descending order, which the schema builder cannot express',
            $direction !== null && $direction !== 'A' => "has the unknown direction {$direction}",
            ! $maria && $this->text($part, 'visible') !== 'YES' => 'is invisible, which the schema builder cannot express',
            $maria && $this->text($part, 'ignored') !== 'NO' => 'is ignored, which the schema builder cannot express',
            default => null,
        };
    }

    /**
     * A full-text parser and the options of a vector index are in no catalog table.
     */
    private function definitionProblem(string $definition, string $index, string $column, string $type): ?string
    {
        $key = preg_quote('`'.str_replace('`', '``', $index).'`', '/');

        if ($type === 'FULLTEXT') {
            return preg_match("/^\\s*FULLTEXT KEY {$key} .*WITH PARSER/m", $definition) === 1
                ? 'uses a full-text parser, which the schema builder cannot express'
                : null;
        }

        $column = preg_quote('`'.str_replace('`', '``', $column).'`', '/');

        // What vectorIndex() creates; a server default is not the same.
        return preg_match("/^\\s*VECTOR KEY {$key} \\({$column}\\) `M`='?6'? `DISTANCE`='?cosine'?(?: COMMENT '.*')?,?$/m", $definition) === 1
            ? null
            : 'has vector options other than the ones vectorIndex() creates';
    }

    /**
     * @param  array<string, Row>  $tables
     * @return list<Problem>
     */
    private function columnProblems(MySqlConnection $connection, array $tables): array
    {
        $problems = [];
        $definitions = [];

        foreach ($this->columns($connection, $tables) as $column) {
            ['table' => $table, 'name' => $name] = $column;
            $problem = fn (string $reason): Problem => new Problem('column', $table, $name, $reason);

            if ($column['unknown'] !== '') {
                $problems[] = $problem("has the unknown attribute [{$column['unknown']}]");
            }

            if ($column['period']) {
                $problems[] = $problem('belongs to system versioning, which the schema builder cannot express');
            }

            // Laravel reads the comment "0" as none.
            if ($column['comment'] === '0') {
                $problems[] = $problem('has the comment "0", which Laravel does not report');
            }

            if ($column['enum'] !== null && in_array($column['charset'], self::BEYOND_UTF8MB3, true)
                && str_contains(implode('', $column['enum']), '?')) {
                $problems[] = $problem('has a value with "?", which the catalog also shows for characters such as emoji');
            }

            // MariaDB shows those characters as "?" in expressions too; only the table definition has them.
            if ($connection->isMaria()) {
                foreach ([$column['generated'], $column['expression'] ? $column['default'] : null] as $expression) {
                    if ($expression !== null && str_contains($expression, '?')) {
                        $definitions[$table] ??= $this->definition($connection, $table);

                        if (! str_contains($definitions[$table], $expression)) {
                            $problems[] = $problem('has an expression that the catalog does not show completely');
                        }
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * @return list<Problem>
     */
    private function tableProblems(MySqlConnection $connection): array
    {
        $prefix = $connection->getTablePrefix();
        [$configuredEngine, $configuredOptions] = $this->configuredEngine($connection);
        $problems = [];

        foreach ($this->tables($connection) as $row) {
            $fullName = $this->text($row, 'name');
            $type = $this->text($row, 'type');

            if ($type === 'SEQUENCE') {
                $problems[] = new Problem('sequence', null, $fullName, 'standalone sequences are not supported');
            }

            if ($type === 'SEQUENCE' || $type === 'VIEW' || ! str_starts_with($fullName, $prefix)) {
                continue;
            }

            $table = substr($fullName, strlen($prefix));

            if ($type === 'SYSTEM VERSIONED') {
                $problems[] = new Problem('option', $table, 'system_versioning', 'system versioning is not supported');
            } elseif ($type !== 'BASE TABLE') {
                $problems[] = new Problem('table', null, $table, "has the unknown table type {$type}");

                continue;
            }

            $options = $this->options($this->nullableText($row, 'options') ?? '');
            unset($options['partitioned']);

            // The loader writes the connection's options only for a table that keeps the connection's engine.
            $written = strcasecmp($this->text($row, 'engine'), $configuredEngine) === 0
                ? $configuredOptions
                : [];

            foreach ($options as $name => $option) {
                if (strcasecmp($written[$name] ?? '', $option) !== 0) {
                    $problems[] = new Problem('option', $table, $name, "has the table option [{$option}], which the schema builder cannot express");
                }
            }

            foreach (array_diff_key($written, $options) as $name => $option) {
                $same = $name === 'row_format'
                    && strcasecmp('row_format='.$this->text($row, 'row_format'), $option) === 0;

                if (! $same) {
                    $problems[] = new Problem('option', $table, $name, "lacks [{$option}], which the connection's engine setting would add");
                }
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, Row>  $tables
     * @return list<Problem>
     */
    private function constraintProblems(MySqlConnection $connection, array $tables): array
    {
        $checks = $this->checks($connection, $tables);
        $json = $this->jsonColumns($this->columns($connection, $tables), $checks);
        $problems = [];
        $seen = [];
        $definitions = [];

        foreach ($checks as $row) {
            $table = $this->text($row, 'table_name');
            $name = $this->text($row, 'name');

            if (($row['level'] ?? null) === 'Column' && isset($json[$table][$name])) {
                continue;
            }

            // MariaDB lets a column check and a table check share a name.
            $count = $seen[$table][$name] = ($seen[$table][$name] ?? 0) + 1;
            $reason = 'check constraints are not supported';

            // MariaDB lists a period as a check, and keys that use it in no catalog.
            if (($row['level'] ?? null) === 'Table') {
                $definitions[$table] ??= $this->definition($connection, $table);
                $reason = $this->periodProblem($definitions[$table], $name) ?? $reason;
            }

            $problems[] = new Problem('check', $table, $count > 1 ? "{$name}#{$count}" : $name, $reason);
        }

        $others = $this->inTables($connection, $tables, $this->select($connection,
            'select table_name as table_name, constraint_name as name, constraint_type as type '
            .'from information_schema.table_constraints where constraint_schema = ? order by table_name, constraint_name'));

        foreach ($others as $row) {
            $type = $this->text($row, 'type');

            if (! in_array($type, ['PRIMARY KEY', 'UNIQUE', 'FOREIGN KEY', 'CHECK'], true)) {
                $problems[] = new Problem('constraint', $this->text($row, 'table_name'), $this->text($row, 'name'), "has the unknown constraint type {$type}");
            }
        }

        return $problems;
    }

    private function periodProblem(string $definition, string $check): ?string
    {
        if (! str_contains($definition, "PERIOD FOR {$this->quote($check)} (")) {
            return null;
        }

        return str_contains($definition, ' WITHOUT OVERLAPS')
            ? 'is a period, which is not supported; without it the unique keys of the table lose WITHOUT OVERLAPS'
            : 'is a period, which is not supported';
    }

    /**
     * @param  array<string, Row>  $tables
     * @return list<Problem>
     */
    private function foreignKeyProblems(MySqlConnection $connection, array $tables): array
    {
        $problems = [];

        foreach ($this->foreignKeys($connection, $tables) as $row) {
            $unknown = array_filter([
                'match option' => $this->text($row, 'match_option') === 'NONE' ? null : $this->text($row, 'match_option'),
                'update rule' => $this->knownAction($this->text($row, 'update_rule')) ? null : $this->text($row, 'update_rule'),
                'delete rule' => $this->knownAction($this->text($row, 'delete_rule')) ? null : $this->text($row, 'delete_rule'),
            ]);

            foreach ($unknown as $what => $value) {
                $problems[] = new Problem('foreign', $this->text($row, 'table_name'), $this->text($row, 'name'), "has the unknown {$what} {$value}");
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, Row>  $tables
     * @return list<Problem>
     */
    private function partitionProblems(MySqlConnection $connection, array $tables): array
    {
        $rows = $this->inTables($connection, $tables, $this->select($connection,
            'select distinct table_name as table_name from information_schema.partitions '
            .'where table_schema = ? and partition_name is not null order by table_name'));

        return array_map(
            fn (array $row): Problem => new Problem('partition', null, $this->text($row, 'table_name'), 'partitioned tables are not supported'),
            $rows,
        );
    }

    /**
     * MySQL keeps engine attributes outside the catalog tables that list
     * columns, tables and indexes.
     *
     * @param  array<string, Row>  $tables
     * @return list<Problem>
     */
    private function attributeProblems(MySqlConnection $connection, array $tables): array
    {
        if ($connection->isMaria()) {
            return [];
        }

        $exists = $this->select($connection, 'select table_name as name from information_schema.tables '
            ."where table_schema = 'information_schema' and table_name = 'COLUMNS_EXTENSIONS'", scoped: false);

        // Added in MySQL 8.0.21, together with the attributes.
        if ($exists === []) {
            return [];
        }

        $reason = 'has an engine attribute, which the schema builder cannot express';
        $where = '(engine_attribute is not null or secondary_engine_attribute is not null)';
        $problems = [];

        foreach ($this->inTables($connection, $tables, $this->select($connection,
            'select table_name as table_name, column_name as name from information_schema.columns_extensions '
            ."where table_schema = ? and {$where} order by table_name, column_name")) as $row) {
            $problems[] = new Problem('column', $this->text($row, 'table_name'), $this->text($row, 'name'), $reason);
        }

        foreach ($this->inTables($connection, $tables, $this->select($connection,
            'select table_name as table_name from information_schema.tables_extensions '
            ."where table_schema = ? and {$where} order by table_name")) as $row) {
            $problems[] = new Problem('option', $this->text($row, 'table_name'), 'engine_attribute', $reason);
        }

        foreach ($this->inTables($connection, $tables, $this->select($connection,
            'select table_name as table_name, constraint_name as name from information_schema.table_constraints_extensions '
            ."where constraint_schema = ? and {$where} order by table_name, constraint_name")) as $row) {
            $table = $this->text($row, 'table_name');
            $name = $this->text($row, 'name');
            $problems[] = $name === 'PRIMARY'
                ? new Problem('primary', null, $table, $reason)
                : new Problem('index', $table, $name, $reason);
        }

        return $problems;
    }

    /**
     * @return list<Problem>
     */
    private function objectProblems(MySqlConnection $connection): array
    {
        $prefix = $connection->getTablePrefix();
        $problems = [];

        foreach ($this->select($connection, 'select table_name as name from information_schema.views where table_schema = ? order by table_name') as $row) {
            $problems[] = new Problem('view', null, $this->text($row, 'name'), 'views are not supported');
        }

        $triggers = $this->select($connection, 'select trigger_name as name, event_object_table as table_name '
            .'from information_schema.triggers where trigger_schema = ? order by trigger_name');

        foreach ($triggers as $row) {
            $table = $this->text($row, 'table_name');

            if (str_starts_with($table, $prefix)) {
                $problems[] = new Problem('trigger', substr($table, strlen($prefix)), $this->text($row, 'name'), 'triggers are not supported');
            }
        }

        $routines = $this->select($connection, 'select routine_name as name, routine_type as type '
            .'from information_schema.routines where routine_schema = ? order by routine_name, routine_type');
        $seen = [];

        foreach ($routines as $row) {
            $type = strtolower($this->text($row, 'type'));
            $kind = in_array($type, ['function', 'procedure'], true) ? $type : 'routine';
            $name = $this->text($row, 'name');
            $count = $seen[$kind][$name] = ($seen[$kind][$name] ?? 0) + 1;
            $problems[] = new Problem($kind, null, $count > 1 ? "{$name}#{$count}" : $name, 'stored routines are not supported');
        }

        foreach ($this->select($connection, 'select event_name as name from information_schema.events where event_schema = ? order by event_name') as $row) {
            $problems[] = new Problem('event', null, $this->text($row, 'name'), 'events are not supported');
        }

        return $problems;
    }

    /**
     * The storage engine and collation a table gets from Schema::create() when the file names none.
     *
     * @return array{string, string}
     */
    private function loadedDefaults(MySqlConnection $connection): array
    {
        $row = $this->select($connection, 'select @@default_storage_engine as engine, @@collation_database as collation', scoped: false)[0];
        $engine = $this->configuredEngine($connection)[0];
        $engine = $engine === '' ? $this->text($row, 'engine') : $engine;
        $collation = $connection->getConfig('collation');

        if (is_string($collation) && $collation !== '') {
            return [$engine, $collation];
        }

        // A charset without a collation gets the charset's default, not the database's.
        $charset = $connection->getConfig('charset');

        if (is_string($charset) && $charset !== '') {
            $rows = $this->select($connection, 'select default_collate_name as collation from information_schema.character_sets '
                .'where character_set_name = ?', [$charset], scoped: false);

            return [$engine, $this->text($rows[0] ?? $row, 'collation')];
        }

        return [$engine, $this->text($row, 'collation')];
    }

    /**
     * Laravel copies the "engine" setting into the statement, options and all.
     *
     * @return array{string, array<string, string>}
     */
    private function configuredEngine(MySqlConnection $connection): array
    {
        $configured = $connection->getConfig('engine');
        [$engine, $options] = [...preg_split('/\s+/', trim(is_string($configured) ? $configured : ''), 2) ?: [''], ''];

        return [$engine, $this->options((string) preg_replace('/\s*=\s*/', '=', $options))];
    }

    /**
     * @return array<string, string> Each "name=value" or bare word, by lower-case name.
     */
    private function options(string $options): array
    {
        preg_match_all('/([^\s=]+)(?:=("[^"]*"|\'[^\']*\'|[^\s]+))?/', $options, $matches, PREG_SET_ORDER);
        $named = [];

        foreach ($matches as $match) {
            $named[strtolower($match[1])] = $match[0];
        }

        return $named;
    }

    /**
     * @return array<string, Row> Base tables that carry the prefix, by their name without it.
     */
    private function baseTables(MySqlConnection $connection): array
    {
        $prefix = $connection->getTablePrefix();
        $tables = [];

        foreach ($this->tables($connection) as $row) {
            $name = $this->text($row, 'name');

            if (in_array($this->text($row, 'type'), ['BASE TABLE', 'SYSTEM VERSIONED'], true) && str_starts_with($name, $prefix)) {
                $tables[substr($name, strlen($prefix))] = $row;
            }
        }

        return $tables;
    }

    /**
     * @return list<Row>
     */
    private function tables(MySqlConnection $connection): array
    {
        return $this->select($connection, 'select table_name as name, table_type as type, engine as engine, '
            .'row_format as row_format, table_collation as collation, create_options as options, table_comment as comment '
            .'from information_schema.tables where table_schema = ? order by table_name');
    }

    /**
     * Keeps the rows of base tables and removes the prefix from "table_name".
     *
     * @param  array<string, Row>  $tables
     * @param  list<Row>  $rows
     * @return list<Row>
     */
    private function inTables(MySqlConnection $connection, array $tables, array $rows): array
    {
        $prefix = $connection->getTablePrefix();
        $kept = [];

        foreach ($rows as $row) {
            $name = $this->text($row, 'table_name');
            $table = substr($name, strlen($prefix));

            if (str_starts_with($name, $prefix) && isset($tables[$table])) {
                $kept[] = [...$row, 'table_name' => $table];
            }
        }

        return $kept;
    }

    /**
     * @param  array<string, Row>  $tables
     * @return list<ColumnRow>
     */
    private function columns(MySqlConnection $connection, array $tables): array
    {
        $maria = $connection->isMaria();
        $srid = $maria ? '' : ', srs_id as srid';
        $rows = $this->inTables($connection, $tables, $this->select($connection,
            'select table_name as table_name, column_name as name, column_default as column_default, data_type as data_type, '
            .'column_type as column_type, character_set_name as charset, collation_name as collation, extra as extra, '
            ."generation_expression as generation_expression, column_comment as comment{$srid} "
            .'from information_schema.columns where table_schema = ? order by table_name, ordinal_position'));
        $srids = $maria ? $this->mariaSrids($connection, $tables) : [];
        $columns = [];

        foreach ($rows as $row) {
            $table = $this->text($row, 'table_name');
            $name = $this->text($row, 'name');
            $dataType = $this->text($row, 'data_type');
            $type = $this->text($row, 'column_type');
            $extra = $this->extra($this->text($row, 'extra'));
            $generated = $this->nullableText($row, 'generation_expression');
            $generated = $generated === '' ? null : $generated;
            $default = $this->nullableText($row, 'column_default');

            if ($maria) {
                [$default, $expression] = $this->mariaDefault($default);
            } else {
                $expression = $default !== null && $extra['defaultGenerated'];
                $default = $expression ? $this->mysqlExpression((string) $default) : $default;
                $generated = $generated === null ? null : $this->mysqlExpression($generated);
            }

            $columns[] = [
                'table' => $table,
                'name' => $name,
                'type' => $type,
                'dataType' => $dataType,
                'charset' => $this->nullableText($row, 'charset'),
                'collation' => $this->nullableText($row, 'collation'),
                'default' => $default,
                'expression' => $expression,
                'generated' => $generated,
                'stored' => $extra['stored'],
                'autoIncrement' => $extra['autoIncrement'],
                'onUpdate' => $extra['onUpdate'],
                'invisible' => $extra['invisible'],
                // MariaDB reports 0 for none; MySQL tells an explicit SRID 0 from none.
                'srid' => $maria ? $srids[$table][$name] ?? null : $this->nullableInt($row, 'srid'),
                'enum' => $dataType === 'enum' || $dataType === 'set' ? $this->enumValues($type) : null,
                'comment' => $this->text($row, 'comment'),
                'unknown' => $extra['unknown'],
                // The period columns of a system-versioned table, where they are declared.
                'period' => $maria && ($generated === 'ROW START' || $generated === 'ROW END'),
            ];
        }

        return $columns;
    }

    /**
     * MariaDB leaves the SRID out of the column type and of SHOW CREATE TABLE.
     *
     * @param  array<string, Row>  $tables
     * @return array<string, array<string, int>>
     */
    private function mariaSrids(MySqlConnection $connection, array $tables): array
    {
        $rows = $this->inTables($connection, $tables, $this->select($connection,
            'select f_table_name as table_name, g_geometry_column as name, srid as srid '
            .'from information_schema.geometry_columns where f_table_schema = ?'));
        $srids = [];

        foreach ($rows as $row) {
            if ($this->integer($row, 'srid') !== 0) {
                $srids[$this->text($row, 'table_name')][$this->text($row, 'name')] = $this->integer($row, 'srid');
            }
        }

        return $srids;
    }

    /**
     * Words of "extra" combine, such as "DEFAULT_GENERATED on update CURRENT_TIMESTAMP INVISIBLE".
     *
     * @return array{autoIncrement: bool, defaultGenerated: bool, stored: bool, onUpdate: ?string, invisible: bool, unknown: string}
     */
    private function extra(string $extra): array
    {
        $take = function (string $word) use (&$extra): ?string {
            if (preg_match("/\\b{$word}/i", $extra, $match) !== 1) {
                return null;
            }

            $extra = str_replace($match[0], '', $extra);

            return $match[1] ?? $match[0];
        };

        $onUpdate = $take('on update (current_timestamp(?:\(\d*\))?)');
        $autoIncrement = $take('auto_increment') !== null;
        $defaultGenerated = $take('DEFAULT_GENERATED') !== null;
        $stored = $take('STORED GENERATED') !== null;
        // Virtual is what a generated column is when not stored.
        $take('VIRTUAL GENERATED');
        $invisible = $take('INVISIBLE') !== null;

        return [
            'autoIncrement' => $autoIncrement,
            'defaultGenerated' => $defaultGenerated,
            'stored' => $stored,
            'onUpdate' => $onUpdate,
            'invisible' => $invisible,
            'unknown' => trim($extra, " \t,"),
        ];
    }

    /**
     * MariaDB writes a literal as SQL: quoted, or a bare number. "NULL" means
     * there is no default, and anything else is an expression.
     *
     * @return array{?string, bool}
     */
    private function mariaDefault(?string $default): array
    {
        return match (true) {
            $default === null, $default === 'NULL' => [null, false],
            preg_match(self::QUOTED, $default) === 1 => [$this->sqlString($default), false],
            preg_match('/^-?\d+(?:\.\d+)?(?:e[+-]?\d+)?$/i', $default) === 1 => [$default, false],
            default => [$default, true],
        };
    }

    /**
     * MySQL escapes backslashes and quotes of a stored expression once more,
     * and encodes its UTF-8 bytes a second time, as if they were Latin-1.
     */
    private function mysqlExpression(string $expression): string
    {
        // A server without the second encoding gives bytes here that are not UTF-8.
        if (preg_match('/^[\x00-\x{FF}]*$/u', $expression) === 1) {
            $decoded = mb_convert_encoding($expression, 'ISO-8859-1', 'UTF-8');
            $expression = mb_check_encoding($decoded, 'UTF-8') ? $decoded : $expression;
        }

        return (string) preg_replace('/\\\\([\\\\\'])/', '$1', $expression);
    }

    /**
     * The literal defaults as the server applies them, which the catalog may
     * not show. The outer join gives one row without reading any data.
     *
     * @param  list<string>  $columns
     * @return array<string, string>
     */
    private function storedDefaults(MySqlConnection $connection, string $table, array $columns): array
    {
        $selects = array_map(fn (string $column, int $i): string => "default({$this->quote($column)}) as d{$i}", $columns, array_keys($columns));
        $row = $this->select($connection, 'select '.implode(', ', $selects)." from {$this->qualified($connection, $table)} "
            .'right join (select 1) as phema_one on 1 = 0', scoped: false)[0];
        $defaults = [];

        foreach ($columns as $i => $column) {
            $defaults[$column] = $this->text($row, "d{$i}");
        }

        return $defaults;
    }

    private function definition(MySqlConnection $connection, string $table): string
    {
        $row = $this->select($connection, "show create table {$this->qualified($connection, $table)}", scoped: false)[0];

        return $this->text($row, 'create table');
    }

    private function qualified(MySqlConnection $connection, string $table): string
    {
        return $this->quote($this->schema($connection)).'.'.$this->quote($connection->getTablePrefix().$table);
    }

    private function quote(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    /**
     * MariaDB names a check per table, MySQL per schema and leaves the table out.
     *
     * @param  array<string, Row>  $tables
     * @return list<Row>
     */
    private function checks(MySqlConnection $connection, array $tables): array
    {
        $sql = $connection->isMaria()
            ? 'select table_name as table_name, constraint_name as name, level as level, check_clause as clause '
                .'from information_schema.check_constraints where constraint_schema = ? order by table_name, constraint_name, level'
            : 'select t.table_name as table_name, c.constraint_name as name, c.check_clause as clause '
                .'from information_schema.check_constraints c join information_schema.table_constraints t '
                .'on t.constraint_schema = c.constraint_schema and t.constraint_name = c.constraint_name '
                ."and t.constraint_type = 'CHECK' where c.constraint_schema = ? order by t.table_name, c.constraint_name";

        return $this->inTables($connection, $tables, $this->select($connection, $sql));
    }

    /**
     * MariaDB's JSON is a longtext with a json_valid check of its own.
     *
     * @param  list<ColumnRow>  $columns
     * @param  list<Row>  $checks
     * @return array<string, array<string, true>>
     */
    private function jsonColumns(array $columns, array $checks): array
    {
        $longtext = [];

        foreach ($columns as $column) {
            if ($column['dataType'] === 'longtext') {
                $longtext[$column['table']][$column['name']] = true;
            }
        }

        $json = [];

        foreach ($checks as $row) {
            $table = $this->text($row, 'table_name');
            $name = $this->text($row, 'name');

            if (($row['level'] ?? null) === 'Column' && isset($longtext[$table][$name])
                && $this->text($row, 'clause') === "json_valid({$this->quote($name)})") {
                $json[$table][$name] = true;
            }
        }

        return $json;
    }

    /**
     * @param  array<string, Row>  $tables
     * @return list<Row>
     */
    private function foreignKeys(MySqlConnection $connection, array $tables): array
    {
        return $this->inTables($connection, $tables, $this->select($connection,
            'select table_name as table_name, constraint_name as name, match_option as match_option, '
            .'update_rule as update_rule, delete_rule as delete_rule from information_schema.referential_constraints '
            .'where constraint_schema = ? order by table_name, constraint_name'));
    }

    private function knownAction(string $rule): bool
    {
        return in_array($rule, ['NO ACTION', 'RESTRICT', 'CASCADE', 'SET NULL', 'SET DEFAULT'], true);
    }

    /**
     * An unknown rule becomes null here and a problem in problems().
     *
     * @return 'cascade'|'restrict'|'set null'|'set default'|null
     */
    private function action(string $rule, bool $maria): ?string
    {
        return match ($rule) {
            'CASCADE' => 'cascade',
            'SET NULL' => 'set null',
            'SET DEFAULT' => 'set default',
            // MariaDB does not report which of the two was written.
            'RESTRICT' => $maria ? null : 'restrict',
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    private function enumValues(string $type): array
    {
        preg_match_all("/'(?:[^'\\\\]|''|\\\\.)*'/s", $type, $matches);

        return array_map($this->sqlString(...), $matches[0]);
    }

    private function sqlString(string $literal): string
    {
        return (string) preg_replace_callback(
            "/''|\\\\(.)/s",
            fn (array $match): string => match ($match[1] ?? "'") {
                '0' => "\0",
                'b' => "\x08",
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                'Z' => "\x1A",
                default => $match[1] ?? "'",
            },
            substr($literal, 1, -1),
        );
    }

    private function mysql(Connection $connection): MySqlConnection
    {
        return $connection instanceof MySqlConnection
            ? $connection
            : throw new LogicException('MySqlInspector needs a MySQL or MariaDB connection.');
    }

    private function schema(MySqlConnection $connection): string
    {
        return $connection->getSchemaBuilder()->getCurrentSchemaName()
            ?? throw new RuntimeException('The connection has no current database.');
    }

    /**
     * @param  list<string>  $bindings  After the schema, which comes first when scoped.
     * @return list<Row> With lower-case keys.
     */
    private function select(MySqlConnection $connection, string $sql, array $bindings = [], bool $scoped = true): array
    {
        if ($scoped) {
            array_unshift($bindings, $this->schema($connection));
        }

        $rows = [];

        foreach ($connection->selectFromWriteConnection($sql, $bindings) as $row) {
            $values = [];

            foreach ((array) $row as $key => $value) {
                $values[strtolower((string) $key)] = $value;
            }

            $rows[] = $values;
        }

        return $rows;
    }

    /**
     * @param  Row  $row
     */
    private function text(array $row, string $key): string
    {
        return $this->nullableText($row, $key)
            ?? throw new UnexpectedValueException("The catalog value [{$key}] is null.");
    }

    /**
     * @param  Row  $row
     */
    private function nullableText(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return $value === null || is_string($value)
            ? $value
            : throw new UnexpectedValueException("The catalog value [{$key}] is not a string.");
    }

    /**
     * @param  Row  $row
     */
    private function integer(array $row, string $key): int
    {
        return $this->nullableInt($row, $key)
            ?? throw new UnexpectedValueException("The catalog value [{$key}] is null.");
    }

    /**
     * @param  Row  $row
     */
    private function nullableInt(array $row, string $key): ?int
    {
        $value = $row[$key] ?? null;

        return match (true) {
            $value === null => null,
            is_numeric($value) => (int) $value,
            default => throw new UnexpectedValueException("The catalog value [{$key}] is not a number."),
        };
    }
}
