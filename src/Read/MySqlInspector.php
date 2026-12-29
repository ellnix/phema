<?php

declare(strict_types=1);

namespace Phema\Read;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use LogicException;
use Phema\Model\Index;
use Phema\Model\Problem;
use RuntimeException;
use UnexpectedValueException;

/**
 * Reads MySQL and MariaDB catalogs. What a server reports depends on the server,
 * so it is asked with isMaria(), never read from the driver name. Every public
 * method reads with an empty sql_mode, which the modes would otherwise change
 * the quoting of, and restores the session's.
 *
 * @phpstan-type Row array<string, mixed>
 * @phpstan-type ColumnRow array{table: string, name: string, type: string, dataType: string, charset: ?string,
 *     collation: ?string, default: ?string, expression: bool, generated: ?string, stored: bool, autoIncrement: bool,
 *     onUpdate: ?string, invisible: bool, srid: ?int, enum: ?list<string>, comment: string, unknown: string, period: bool,
 *     nullable: bool, garbled: bool}
 * @phpstan-type Session array{mode: string, charset: string}
 */
final class MySqlInspector implements Inspector
{
    /** Character sets the catalog, which is utf8mb3, cannot show completely. */
    private const array BEYOND_UTF8MB3 = ['utf8mb4', 'utf16', 'utf16le', 'utf32', 'gb18030'];

    /** Engines whose table options the catalog or SHOW CREATE TABLE shows completely. */
    private const array ENGINES = ['innodb', 'myisam', 'memory', 'csv', 'archive', 'blackhole', 'aria'];

    private const string QUOTED = "/^'(?:[^'\\\\]|''|\\\\.)*'$/s";

    public function indexes(Connection $connection): array
    {
        return $this->reading($connection, fn (MySqlConnection $connection): array => $this->readIndexes($connection)[0]);
    }

    public function columnFacts(Connection $connection): array
    {
        return $this->reading($connection, $this->readColumnFacts(...));
    }

    public function foreignKeyFacts(Connection $connection): array
    {
        return $this->reading($connection, $this->readForeignKeyFacts(...));
    }

    public function tableFacts(Connection $connection): array
    {
        return $this->reading($connection, $this->readTableFacts(...));
    }

    public function problems(Connection $connection): array
    {
        return $this->reading($connection, $this->readProblems(...));
    }

    /**
     * @param  Session  $session
     * @return array<string, array<string, array{type?: string, default: ?string, defaultIsExpression: bool, autoIncrement: bool, generated: ?string, stored: bool, collation: ?string, srid: ?int, onUpdate: ?string, invisible: bool, enum: ?list<string>}>>
     */
    private function readColumnFacts(MySqlConnection $connection, array $session): array
    {
        $tables = $this->baseTables($connection);
        $columns = $this->columns($connection, $tables);
        $json = $this->jsonColumns($columns, $this->checks($connection, $tables));
        $facts = [];
        $unsure = [];

        foreach ($columns as $column) {
            if ($this->mayBeIncomplete($column)) {
                $unsure[$column['table']][] = $column;
            }
        }

        $stored = [];

        foreach ($unsure as $table => $doubtful) {
            $stored[$table] = $this->storedDefaults($connection, (string) $table, $doubtful);
        }

        foreach ($columns as $column) {
            ['table' => $table, 'name' => $name] = $column;
            $isJson = isset($json[$table][$name]);
            $zero = $this->isImpliedZeroDefault($connection, $column);
            // JSON brings utf8mb4_bin with it; anything else gets the table's collation anyway.
            $implied = $isJson ? 'utf8mb4_bin' : $this->nullableText($tables[$table], 'collation');

            $facts[$table][$name] = [
                // Also for a longtext: Laravel calls one JSON for any json_valid check.
                ...($column['dataType'] === 'longtext' ? ['type' => $isJson ? 'json' : $column['type']] : []),
                'default' => $zero ? null : $stored[$table][$name] ?? $column['default'],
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
        }

        return $facts;
    }

    /**
     * @return array<string, array<string, array{onUpdate: 'cascade'|'restrict'|'set null'|'set default'|null, onDelete: 'cascade'|'restrict'|'set null'|'set default'|null}>>
     */
    private function readForeignKeyFacts(MySqlConnection $connection): array
    {
        $facts = [];

        foreach ($this->foreignKeys($connection, $this->baseTables($connection)) as $row) {
            $facts[$this->text($row, 'table_name')][$this->text($row, 'name')] = [
                'onUpdate' => $this->action($this->text($row, 'update_rule'), $connection->isMaria()),
                'onDelete' => $this->action($this->text($row, 'delete_rule'), $connection->isMaria()),
            ];
        }

        return $facts;
    }

    /**
     * @return array<string, array{comment: string, engine: ?string, collation: ?string}>
     */
    private function readTableFacts(MySqlConnection $connection): array
    {
        [$engine, $collation] = $this->loadedDefaults($connection);
        $facts = [];

        foreach ($this->baseTables($connection) as $table => $row) {
            $ownEngine = $this->text($row, 'engine');
            $ownCollation = $this->text($row, 'collation');
            $facts[$table] = [
                'comment' => $this->text($row, 'comment'),
                // Null also for an engine problems() refuses, so that ignoring it leaves it out.
                'engine' => strcasecmp($ownEngine, $engine) === 0 || ! $this->supportsEngine($ownEngine) ? null : $ownEngine,
                'collation' => $ownCollation === $collation ? null : $ownCollation,
            ];
        }

        return $facts;
    }

    /**
     * @param  Session  $session
     * @return list<Problem>
     */
    private function readProblems(MySqlConnection $connection, array $session): array
    {
        $tables = $this->baseTables($connection);
        $definitions = [];

        foreach (array_keys($tables) as $table) {
            $definitions[$table] = $this->definition($connection, (string) $table);
        }

        $this->assertNothingHidden($connection, $tables, $definitions);

        return [
            ...$this->readIndexes($connection)[1],
            ...$this->columnProblems($connection, $tables, $definitions, $session),
            ...$this->tableProblems($connection),
            ...$this->definitionProblems($tables, $definitions),
            ...$this->constraintProblems($connection, $tables, $definitions),
            ...$this->foreignKeyProblems($connection, $tables),
            ...$this->partitionProblems($connection, $tables),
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
                    $reason = match (true) {
                        $type === 'FULLTEXT' => $definitions[$table]->hasParser($name)
                            ? 'uses a full-text parser, which the schema builder cannot express'
                            : null,
                        // Only MariaDbGrammar creates a vector index.
                        $connection->getDriverName() !== 'mariadb' => 'is a vector index, which only the mariadb driver can create',
                        default => $this->vectorProblem($definitions[$table], $name),
                    };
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

    private function vectorProblem(MySqlDefinition $definition, string $index): ?string
    {
        // What vectorIndex() creates; a server default is not the same.
        return preg_match("/^\\(`(?:[^`]|``)*`\\) `M`='?6'? `DISTANCE`='?cosine'?(?: COMMENT '.*')?$/", $definition->keys()[$index] ?? '') === 1
            ? null
            : 'has vector options other than the ones vectorIndex() creates';
    }

    /**
     * A user without the privileges sees no foreign keys in MariaDB's catalog,
     * which would leave them out without a word.
     *
     * @param  array<string, Row>  $tables
     * @param  array<array-key, MySqlDefinition>  $definitions
     */
    private function assertNothingHidden(MySqlConnection $connection, array $tables, array $definitions): void
    {
        $listed = [];

        foreach ($this->foreignKeys($connection, $tables) as $row) {
            $listed[$this->text($row, 'table_name')][] = $this->text($row, 'name');
        }

        foreach ($definitions as $table => $definition) {
            $hidden = array_diff($definition->foreignKeys(), $listed[$table] ?? []);

            if ($hidden !== []) {
                throw new RuntimeException("The catalog hides foreign keys of [{$table}] from this user. Dump with a user that also has the REFERENCES or SHOW VIEW privilege.");
            }
        }
    }

    /**
     * @param  array<string, Row>  $tables
     * @param  array<array-key, MySqlDefinition>  $definitions
     * @return list<Problem>
     */
    private function definitionProblems(array $tables, array $definitions): array
    {
        $problems = [];

        foreach ($definitions as $table => $definition) {
            $table = (string) $table;

            foreach ($definition->columns() as $name => $line) {
                foreach ($definition->unknownOptions($line) as $option) {
                    $problems[] = new Problem('column', $table, (string) $name, "has [{$option}], which the schema builder cannot express");
                }
            }

            foreach ($definition->keys() as $name => $line) {
                $vector = $definition->contains("VECTOR KEY {$this->quote((string) $name)} (");

                // vectorProblem() judges the options of a vector index.
                foreach (array_diff($definition->unknownOptions($line), $vector ? ['M', 'DISTANCE'] : []) as $option) {
                    $reason = "has [{$option}], which the schema builder cannot express";
                    $problems[] = $name === 'PRIMARY'
                        ? new Problem('primary', null, $table, $reason)
                        : new Problem('index', $table, (string) $name, $reason);
                }
            }

            // tableProblems() judges what the catalog lists, under the same names.
            $listed = array_map(strval(...), array_keys($this->options($this->nullableText($tables[$table], 'options') ?? '')));
            $known = ['engine', 'auto_increment', 'default charset', 'collate', 'comment', ...$listed];

            // Aria writes this default out; another value is listed in create_options.
            if (strcasecmp($this->text($tables[$table], 'engine'), 'Aria') === 0) {
                $known[] = 'page_checksum';
            }

            foreach (array_diff($definition->tableOptions(), $known) as $option) {
                $problems[] = new Problem('option', $table, $option, "has the table option {$option}, which the schema builder cannot express");
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, Row>  $tables
     * @param  array<array-key, MySqlDefinition>  $definitions
     * @param  Session  $session
     * @return list<Problem>
     */
    private function columnProblems(MySqlConnection $connection, array $tables, array $definitions, array $session): array
    {
        $problems = [];
        $strict = str_contains($session['mode'], 'STRICT_');

        foreach ($this->columns($connection, $tables) as $column) {
            ['table' => $table, 'name' => $name] = $column;
            $problem = fn (string $reason): Problem => new Problem('column', $table, $name, $reason);

            if ($column['garbled']) {
                $problems[] = $problem('has an expression with bytes that are not text');
            }

            // Also the clause SHOW CREATE TABLE leaves out after "drop default", which rejects rows that omit the column.
            if ($column['nullable'] && $column['default'] === null && $column['generated'] === null && ! $column['autoIncrement']
                // MySQL never writes it for these.
                && ! (! $connection->isMaria() && preg_match('/(?:text|blob)$/', $column['dataType']) === 1)
                && ! $definitions[$table]->hasDefault($name)) {
                $problems[] = $problem('is nullable and has no default, which the schema builder cannot express');
            }

            if ($column['enum'] !== null && $column['collation'] === null) {
                $problems[] = $problem('is an enum or set of the binary character set, which the schema builder cannot express');
            }

            if ($strict && ! $this->isImpliedZeroDefault($connection, $column) && $this->isRefusedDate($column, $session['mode'])) {
                $problems[] = $problem("has the default {$column['default']}, which the sql_mode of this connection refuses");
            }

            if ($this->mayBeIncomplete($column)) {
                // MariaDB shows a literal of a NOT NULL column nowhere in full.
                if ($connection->isMaria() && ! $column['nullable']) {
                    $problems[] = $problem('has a default with "?", which the catalog also shows for characters such as emoji');
                } elseif ($session['charset'] !== 'utf8mb4') {
                    $stored = $this->storedDefaults($connection, $table, [$column])[$name] ?? '';

                    if (preg_match('/[\x{10000}-\x{10FFFF}]/u', $stored) === 1) {
                        $problems[] = $problem('has a default with characters that the connection charset cannot carry; connect with utf8mb4');
                    }
                }
            }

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

            // MariaDB reports the bytes of a non-ASCII string in a default as "xC3xA9", backslashes lost.
            if ($connection->isMaria() && $column['expression'] && $this->hasHexInString((string) $column['default'])) {
                $problems[] = $problem('has an expression with a string that the server does not report exactly');
            }

            // MariaDB shows those characters as "?" in expressions too; only the table definition has them.
            if ($connection->isMaria()) {
                foreach ([$column['generated'], $column['expression'] ? $column['default'] : null] as $expression) {
                    if ($expression !== null && str_contains($expression, '?')) {
                        if (! str_contains($definitions[$table]->columns()[$name] ?? '', $expression)) {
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

            $engine = $this->text($row, 'engine');

            if (! $this->supportsEngine($engine)) {
                $problems[] = new Problem('option', $table, 'engine', "uses the engine {$engine}, whose options the catalog does not show");
            }

            $options = $this->options($this->nullableText($row, 'options') ?? '');
            unset($options['partitioned']);

            // What Aria reports for a table that asked for nothing.
            if (strcasecmp($engine, 'Aria') === 0 && ($options['transactional'] ?? '') === 'transactional=1') {
                unset($options['transactional']);
            }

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
     * @param  array<array-key, MySqlDefinition>  $definitions
     * @return list<Problem>
     */
    private function constraintProblems(MySqlConnection $connection, array $tables, array $definitions): array
    {
        $checks = $this->checks($connection, $tables);
        $json = $this->jsonColumns($this->columns($connection, $tables), $checks);
        $problems = [];
        $seen = [];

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

    private function periodProblem(MySqlDefinition $definition, string $check): ?string
    {
        if (! $definition->contains("PERIOD FOR {$this->quote($check)} (")) {
            return null;
        }

        return $definition->contains(' WITHOUT OVERLAPS')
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
     * @return list<Problem>
     */
    private function objectProblems(MySqlConnection $connection): array
    {
        $prefix = $connection->getTablePrefix();
        $problems = [];

        foreach ($this->select($connection, 'select table_name as name from information_schema.views where table_schema = ? order by table_name') as $row) {
            $problems[] = new Problem('view', null, $this->text($row, 'name'), 'views are not supported');
        }

        $triggers = $this->ofSchema($connection, $this->select($connection, 'select trigger_schema as in_schema, trigger_name as name, '
            .'event_object_table as table_name from information_schema.triggers where trigger_schema = ? order by trigger_name'));

        foreach ($triggers as $row) {
            $table = $this->text($row, 'table_name');

            if (str_starts_with($table, $prefix)) {
                $problems[] = new Problem('trigger', substr($table, strlen($prefix)), $this->text($row, 'name'), 'triggers are not supported');
            }
        }

        $routines = $this->ofSchema($connection, $this->select($connection, 'select routine_schema as in_schema, routine_name as name, '
            .'routine_type as type from information_schema.routines where routine_schema = ? order by routine_name, routine_type'));
        $seen = [];

        foreach ($routines as $row) {
            $type = strtolower($this->text($row, 'type'));
            $kind = in_array($type, ['function', 'procedure'], true) ? $type : 'routine';
            $name = $this->text($row, 'name');
            $count = $seen[$kind][$name] = ($seen[$kind][$name] ?? 0) + 1;
            $problems[] = new Problem($kind, null, $count > 1 ? "{$name}#{$count}" : $name, 'stored routines are not supported');
        }

        $events = $this->select($connection, 'select event_schema as in_schema, event_name as name from information_schema.events '
            .'where event_schema = ? order by event_name');

        foreach ($this->ofSchema($connection, $events) as $row) {
            $problems[] = new Problem('event', null, $this->text($row, 'name'), 'events are not supported');
        }

        return $problems;
    }

    /**
     * MariaDB matches these schema names regardless of case, also where "app"
     * and "APP" are two databases.
     *
     * @param  list<Row>  $rows
     * @return list<Row>
     */
    private function ofSchema(MySqlConnection $connection, array $rows): array
    {
        if ((int) $this->text($this->select($connection, 'select concat(@@lower_case_table_names) as value', scoped: false)[0], 'value') !== 0) {
            return $rows;
        }

        $schema = $this->schema($connection);

        return array_values(array_filter($rows, fn (array $row): bool => $this->text($row, 'in_schema') === $schema));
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
        $collation = is_string($collation) ? $collation : '';
        $charset = $connection->getConfig('charset');

        if (! is_string($charset) || preg_match('/^\w+$/', $charset) !== 1) {
            return [$engine, $collation === '' ? $this->text($row, 'collation') : $collation];
        }

        // Asks the server, which knows what "utf8" stands for and which collation a charset gets by default,
        // not the database's.
        $named = $this->select($connection, "select charset(convert('a' using {$charset})) as charset, "
            ."collation(convert('a' using {$charset})) as collation", scoped: false)[0];

        if ($collation === '') {
            return [$engine, $this->text($named, 'collation')];
        }

        return [$engine, (string) preg_replace('/^utf8_/', $this->text($named, 'charset').'_', $collation)];
    }

    /**
     * Laravel copies the "engine" setting into the statement, options and all.
     *
     * @return array{string, array<string, string>}
     */
    private function configuredEngine(MySqlConnection $connection): array
    {
        $configured = $connection->getConfig('engine');
        [$engine, $options] = [...preg_split('/[\s,]+/', trim(is_string($configured) ? $configured : ''), 2) ?: [''], ''];

        return [$engine, $this->options((string) preg_replace('/\s*=\s*/', '=', $options))];
    }

    /**
     * @return array<string, string> Each "name=value" or bare word, by lower-case name.
     */
    private function options(string $options): array
    {
        preg_match_all('/([^\s=,]+)(?:=("[^"]*"|\'[^\']*\'|[^\s,]+))?/', $options, $matches, PREG_SET_ORDER);
        $named = [];

        foreach ($matches as $match) {
            // MariaDB quotes the options an engine defines.
            $named[strtolower(trim($match[1], '`'))] = $match[0];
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
            .'column_type as column_type, is_nullable as is_nullable, character_set_name as charset, collation_name as collation, extra as extra, '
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

            $garbled = false;

            if ($maria) {
                [$default, $expression] = $this->mariaDefault($default);
            } else {
                $expression = $default !== null && $extra['defaultGenerated'];

                foreach ([&$default, &$generated] as $key => &$text) {
                    if ($text !== null && ($key === 1 || $expression)) {
                        $decoded = $this->mysqlExpression($text);
                        $garbled = $garbled || $decoded === null;
                        $text = $decoded ?? $text;
                    }
                }

                unset($text);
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
                'nullable' => $this->text($row, 'is_nullable') === 'YES',
                'garbled' => $garbled,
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
     *
     * @return ?string Null when the bytes are not UTF-8, so that the text cannot be written back.
     */
    private function mysqlExpression(string $expression): ?string
    {
        if (preg_match('/^[\x00-\x{FF}]*$/u', $expression) === 1) {
            $expression = mb_convert_encoding($expression, 'ISO-8859-1', 'UTF-8');
        }

        return mb_check_encoding($expression, 'UTF-8')
            ? (string) preg_replace('/\\\\([\\\\\'])/', '$1', $expression)
            : null;
    }

    private function hasHexInString(string $expression): bool
    {
        preg_match_all("/'(?:[^'\\\\]|''|\\\\.)*'/s", $expression, $strings);

        return preg_grep('/x[0-9A-F]{2}/', $strings[0]) !== [];
    }

    /**
     * Whether a literal default is one the catalog may show as "?" where the
     * column holds another character.
     *
     * @param  ColumnRow  $column
     */
    private function mayBeIncomplete(array $column): bool
    {
        return ! $column['expression'] && $column['default'] !== null && str_contains($column['default'], '?')
            && in_array($column['charset'], self::BEYOND_UTF8MB3, true);
    }

    /**
     * MariaDB gives a NOT NULL datetime with ON UPDATE a zero default of its
     * own, which a strict connection refuses to be told.
     *
     * @param  ColumnRow  $column
     */
    private function isImpliedZeroDefault(MySqlConnection $connection, array $column): bool
    {
        return $connection->isMaria() && ! $column['nullable'] && $column['onUpdate'] !== null
            && $column['default'] !== null && preg_match('/^0000-00-00 00:00:00(?:\.0+)?$/', $column['default']) === 1;
    }

    /**
     * @param  ColumnRow  $column
     */
    private function isRefusedDate(array $column, string $mode): bool
    {
        if ($column['expression'] || $column['default'] === null || ! in_array($column['dataType'], ['date', 'datetime', 'timestamp'], true)) {
            return false;
        }

        return str_starts_with($column['default'], '0000-00-00')
            ? str_contains($mode, 'NO_ZERO_DATE')
            : preg_match('/^\d{4}-(?:00-|\d\d-00)/', $column['default']) === 1 && str_contains($mode, 'NO_ZERO_IN_DATE');
    }

    /**
     * The literal defaults as the server applies them. MySQL writes them in the
     * table definition; MariaDB only hands them out through DEFAULT(), which an
     * outer join answers without reading data, for columns that may be null.
     *
     * @param  list<ColumnRow>  $columns
     * @return array<string, string> Without the columns whose default cannot be had.
     */
    private function storedDefaults(MySqlConnection $connection, string $table, array $columns): array
    {
        $defaults = [];

        if (! $connection->isMaria()) {
            $definition = $this->definition($connection, $table);

            foreach ($columns as ['name' => $name]) {
                $literal = $definition->literalDefault($name) ?? throw new UnexpectedValueException("No default of [{$table}.{$name}] in its definition.");
                $defaults[$name] = str_starts_with($literal, '0x')
                    ? (string) hex2bin(substr($literal, 2))
                    : $this->sqlString($literal);
            }

            return $defaults;
        }

        $columns = array_values(array_filter($columns, fn (array $column): bool => $column['nullable']));

        if ($columns === []) {
            return [];
        }

        $selects = array_map(
            fn (array $column, int $i): string => "hex(convert(default({$this->quote($column['name'])}) using utf8mb4)) as d{$i}",
            $columns,
            array_keys($columns),
        );
        $row = $this->select($connection, 'select '.implode(', ', $selects)." from {$this->qualified($connection, $table)} "
            .'right join (select 1) as phema_one on 1 = 0', scoped: false)[0];

        foreach ($columns as $i => ['name' => $name]) {
            $defaults[$name] = (string) hex2bin($this->text($row, "d{$i}"));
        }

        return $defaults;
    }

    private function definition(MySqlConnection $connection, string $table): MySqlDefinition
    {
        $row = $this->select($connection, "show create table {$this->qualified($connection, $table)}", scoped: false)[0];

        return new MySqlDefinition($this->text($row, 'create table'));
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
     * MariaDB's JSON is a utf8mb4 longtext with a json_valid check of its own.
     *
     * @param  list<ColumnRow>  $columns
     * @param  list<Row>  $checks
     * @return array<string, array<string, true>>
     */
    private function jsonColumns(array $columns, array $checks): array
    {
        $longtext = [];

        foreach ($columns as $column) {
            if ($column['dataType'] === 'longtext' && $column['charset'] === 'utf8mb4') {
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

    /**
     * @template T
     *
     * @param  Closure(MySqlConnection, Session): T  $read
     * @return T
     */
    private function reading(Connection $connection, Closure $read): mixed
    {
        if (! $connection instanceof MySqlConnection) {
            throw new LogicException('MySqlInspector needs a MySQL or MariaDB connection.');
        }

        $row = $this->select($connection, 'select @@session.sql_mode as mode, @@session.character_set_results as charset', scoped: false)[0];
        $session = ['mode' => $this->text($row, 'mode'), 'charset' => $this->nullableText($row, 'charset') ?? 'binary'];

        // Any other charset changes names, comments and defaults on their way here.
        if (! in_array($session['charset'], ['utf8mb4', 'utf8mb3', 'utf8'], true)) {
            throw new RuntimeException("The connection reads results as {$session['charset']}; set its charset to utf8mb4.");
        }

        // MySQL can be told to hide the primary key it generates.
        $gipk = $connection->isMaria() ? [] : $this->select($connection,
            "show variables like 'show\\_gipk\\_in\\_create\\_table\\_and\\_information\\_schema'", scoped: false);

        if (($gipk[0]['value'] ?? 'ON') !== 'ON') {
            throw new RuntimeException('The server hides generated primary keys; set show_gipk_in_create_table_and_information_schema to ON.');
        }

        $connection->statement("set session sql_mode = ''");

        try {
            return $read($connection, $session);
        } finally {
            $connection->statement('set session sql_mode = ?', [$session['mode']]);
        }
    }

    private function supportsEngine(string $engine): bool
    {
        return in_array(strtolower($engine), self::ENGINES, true);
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
