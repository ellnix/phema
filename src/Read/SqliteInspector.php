<?php

declare(strict_types=1);

namespace Phema\Read;

use Illuminate\Database\Connection;
use Phema\Model\Index;
use Phema\Model\Problem;
use RuntimeException;

/**
 * SQLite's pragmas, and for what they hide the CREATE TABLE text.
 *
 * @phpstan-type SqliteTable array{name: string, real: string, virtual: bool, withoutRowid: bool, strict: bool, sql: string}
 */
final class SqliteInspector implements Inspector
{
    public function indexes(Connection $connection): array
    {
        $indexes = [];
        $taken = $this->takenNames($connection);

        foreach ($this->tables($connection) as $table) {
            if (! $table['virtual']) {
                $indexes[$table['name']] = $this->indexesOf($connection, $table, $taken)[0];
            }
        }

        return $indexes;
    }

    public function columnFacts(Connection $connection): array
    {
        $facts = [];

        foreach ($this->tables($connection) as $table) {
            if ($table['virtual']) {
                continue;
            }

            $definition = SqliteDefinition::parse($table['sql']);
            // An integer primary key counts up only as the rowid, which needs no index of its own.
            // WITHOUT ROWID is a problem of its own; ignored, the table is an ordinary one.
            $indexedKey = ! $table['withoutRowid'] && $this->hasKeyIndex($connection, $table);

            foreach ($this->columns($connection, $table['real']) as $position => $column) {
                $written = $definition->columns[$position] ?? null;
                $collation = $written['collation'] ?? null;
                $fact = [
                    // BINARY is what a column has without being told.
                    'collation' => $collation === null || strcasecmp($collation, 'binary') === 0 ? null : $collation,
                    'enum' => $written['enum'] ?? null,
                ];

                if ($indexedKey) {
                    $fact['autoIncrement'] = false;
                }

                if ($column['dflt_value'] !== '') {
                    $fact += $this->defaultFacts($column['dflt_value'], $written['groupedDefault'] ?? null);
                }

                if (in_array($column['hidden'], ['2', '3'], true)) {
                    $fact['generated'] = $written['generated'] ?? null;
                    $fact['stored'] = $column['hidden'] === '3';
                }

                $facts[$table['name']][$column['name']] = $fact;
            }
        }

        return $facts;
    }

    public function foreignKeyFacts(Connection $connection): array
    {
        return [];
    }

    public function tableFacts(Connection $connection): array
    {
        return [];
    }

    public function problems(Connection $connection): array
    {
        $tables = $this->tables($connection);
        $taken = $this->takenNames($connection);
        $problems = $this->objectProblems($connection, $tables);

        foreach ($tables as $table) {
            $name = $table['name'];

            if ($table['virtual']) {
                $problems[] = new Problem('table', null, $name, 'is a virtual table, which is not supported');

                continue;
            }

            if ($table['withoutRowid']) {
                $problems[] = new Problem('option', $name, 'without_rowid', 'is a WITHOUT ROWID table');
            }

            if ($table['strict']) {
                $problems[] = new Problem('option', $name, 'strict', 'is a STRICT table');
            }

            array_push(
                $problems,
                ...$this->textProblems($table),
                ...$this->indexesOf($connection, $table, $taken)[1],
            );
        }

        return $problems;
    }

    /**
     * The tables Laravel lists, under the prefix.
     *
     * @return list<SqliteTable> "name" is without the prefix, "real" with it.
     */
    private function tables(Connection $connection): array
    {
        if (version_compare($connection->getServerVersion(), '3.37.0', '<')) {
            throw new RuntimeException("Phema needs SQLite 3.37 or newer; this is {$connection->getServerVersion()}.");
        }

        $prefix = $connection->getTablePrefix();
        $tables = [];

        foreach ($this->rows($connection,
            "select l.name, l.type, l.wr, l.strict, m.sql from pragma_table_list as l left join sqlite_master as m on m.name = l.name and m.type = 'table' "
            ."where l.schema = 'main' and l.type in ('table', 'virtual') and l.name not like 'sqlite\_%' escape '\' order by l.name"
        ) as $table) {
            if (str_starts_with($table['name'], $prefix)) {
                $tables[] = [
                    'name' => substr($table['name'], strlen($prefix)),
                    'real' => $table['name'],
                    'virtual' => $table['type'] === 'virtual',
                    'withoutRowid' => $table['wr'] === '1',
                    'strict' => $table['strict'] === '1',
                    'sql' => $table['sql'],
                ];
            }
        }

        return $tables;
    }

    /**
     * @return list<array<array-key, string>> In physical order; a NULL is the empty string, which no default is written as.
     */
    private function columns(Connection $connection, string $table): array
    {
        return $this->rows($connection, 'select name, type, dflt_value, pk, hidden from pragma_table_xinfo(?) order by cid', $table);
    }

    /**
     * @return list<array<array-key, string>>
     */
    private function rows(Connection $connection, string $query, string ...$bindings): array
    {
        return array_values(array_map(
            fn (mixed $row): array => array_map(fn (mixed $value): string => is_scalar($value) ? (string) $value : '', (array) $row),
            $connection->selectFromWriteConnection($query, $bindings),
        ));
    }

    /**
     * @param  SqliteTable  $table
     */
    private function hasKeyIndex(Connection $connection, array $table): bool
    {
        return in_array('pk', array_column($this->rows($connection, 'select origin from pragma_index_list(?)', $table['real']), 'origin'), true);
    }

    /**
     * @param  ?string  $group  What stands in the parentheses of a grouped default, as written: the pragma
     *                          drops them, and the newline that ends a comment before the closing one.
     * @return array{default: string, defaultIsExpression: bool}
     */
    private function defaultFacts(string $default, ?string $group): array
    {
        if (preg_match("/\A'(?:[^']++|'')*+'\z/", $default) === 1) {
            return ['default' => str_replace("''", "'", substr($default, 1, -1)), 'defaultIsExpression' => false];
        }

        // SQLite needs parentheses around anything but a single value.
        return ['default' => $group === null ? $default : "({$group})", 'defaultIsExpression' => true];
    }

    /**
     * Every name a new index could collide with, in lower case.
     *
     * @return list<string>
     */
    private function takenNames(Connection $connection): array
    {
        return array_map(
            fn (array $object): string => strtolower($object['name']),
            $this->rows($connection, "select name from sqlite_master where type <> 'trigger'"),
        );
    }

    /**
     * @param  SqliteTable  $table
     * @param  list<string>  $taken
     * @return array{list<Index>, list<Problem>}
     */
    private function indexesOf(Connection $connection, array $table, array $taken): array
    {
        $name = $table['name'];
        $indexes = [];
        $problems = [];
        $definition = SqliteDefinition::parse($table['sql']);
        $collations = [];
        $types = [];
        $primary = [];

        foreach ($this->columns($connection, $table['real']) as $position => $column) {
            $collations[$column['name']] = $definition->columns[$position]['collation'] ?? 'binary';

            $types[$column['name']] = strtolower($column['type']);

            if ($column['pk'] !== '0') {
                $primary[(int) $column['pk']] = $column['name'];
            }
        }

        ksort($primary);
        $primaryReason = null;
        $laravelNames = [];

        foreach ($this->rows($connection, 'select name, "unique", origin, partial from pragma_index_list(?) order by seq desc', $table['real']) as $index) {
            $parts = $this->rows($connection, 'select cid, name, "desc", coll from pragma_index_xinfo(?) where key = 1 order by seqno', $index['name']);
            $columns = array_column($parts, 'name');
            $reason = match (true) {
                $index['partial'] === '1' => 'has a WHERE clause',
                in_array('-2', array_column($parts, 'cid'), true) => 'is on an expression',
                in_array('1', array_column($parts, 'desc'), true) => 'sorts a column in descending order',
                array_filter($parts, fn (array $part): bool => strcasecmp($part['coll'], $collations[$part['name']] ?? 'binary') !== 0) !== [] => 'uses another collation than its column',
                default => null,
            };

            if ($index['origin'] === 'pk') {
                // The columns come from the table; this index only says how they are stored.
                $primaryReason = $reason;

                continue;
            }

            $indexName = $index['name'];

            // An inline UNIQUE has a reserved name, so it gets the one Laravel would give it.
            if ($reason === null && $index['origin'] === 'u') {
                $indexName = str_replace(['-', '.'], '_', strtolower(
                    ($connection->getConfig('prefix_indexes') ? $table['real'] : $name).'_'.implode('_', $columns).'_unique'
                ));

                if (in_array($indexName, $taken, true) || in_array($indexName, $laravelNames, true)) {
                    $reason = "would be named {$indexName}, which is taken";
                    $indexName = $index['name'];
                } else {
                    $laravelNames[] = $indexName;
                }
            }

            if ($reason !== null) {
                $problems[] = new Problem('index', $name, $indexName, $reason);
            } else {
                $indexes[] = new Index($indexName, $columns, $index['unique'] === '1' ? 'unique' : 'index', null, null, false, null);
            }
        }

        // With an index of its own it is not the rowid, and primary() would make it one.
        if ($primaryReason === null && ! $table['withoutRowid'] && count($primary) === 1
            && $types[reset($primary)] === 'integer' && $this->hasKeyIndex($connection, $table)) {
            $primaryReason = 'is an integer key that is not the rowid, as declared with DESC';
        }

        if ($primaryReason !== null) {
            $problems[] = new Problem('primary', null, $name, $primaryReason);
        } elseif ($primary !== []) {
            $indexes[] = new Index('primary', array_values($primary), 'primary', null, null, false, null);
        }

        return [$indexes, $problems];
    }

    /**
     * @param  SqliteTable  $table
     * @return list<Problem>
     */
    private function textProblems(array $table): array
    {
        $name = $table['name'];
        $definition = SqliteDefinition::parse($table['sql']);
        $problems = [];

        foreach (array_keys($definition->unknown) as $word) {
            $word = (string) $word;
            $problems[] = new Problem('option', $name, $word, 'uses "'.strtoupper($word).'", which the schema builder cannot express');
        }

        $seen = [];

        foreach ($definition->checks as $position => $check) {
            $check ??= (string) ($position + 1);
            $count = $seen[$check] = ($seen[$check] ?? 0) + 1;
            $problems[] = new Problem('check', $name, $count > 1 ? "{$check}#{$count}" : $check, 'check constraints other than enums are not supported');
        }

        return $problems;
    }

    /**
     * @param  list<SqliteTable>  $tables
     * @return list<Problem>
     */
    private function objectProblems(Connection $connection, array $tables): array
    {
        $prefix = $connection->getTablePrefix();
        $problems = [];

        foreach ($this->rows($connection, "select type, name, tbl_name from sqlite_master where type in ('view', 'trigger') order by name") as $object) {
            if ($object['type'] === 'view') {
                $problems[] = new Problem('view', null, $object['name'], 'views are not supported');

                continue;
            }

            $table = null;

            foreach ($tables as $candidate) {
                if (strcasecmp($candidate['real'], $object['tbl_name']) === 0) {
                    $table = $candidate['name'];
                }
            }

            // A trigger on a table without the prefix belongs to whoever owns that table.
            $onView = $table === null && str_starts_with($object['tbl_name'], $prefix)
                && $connection->scalar("select count(*) from sqlite_master where type = 'view' and name = ?", [$object['tbl_name']]) > 0;

            if ($table !== null || $onView) {
                $problems[] = new Problem('trigger', $table, $object['name'], 'triggers are not supported');
            }
        }

        return $problems;
    }
}
