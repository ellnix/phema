<?php

declare(strict_types=1);

namespace Phema\Read;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Grammars\Grammar;
use Phema\ServerNames;
use UnexpectedValueException;

/**
 * What Schema::getColumns() and getForeignKeys() report, for all tables of the
 * current schema in one query each: asking table by table costs two round trips
 * per table. The queries are Laravel's, without the filter on one table, and
 * the rows go through Laravel's processor. Where Laravel releases ask
 * differently, what the installed grammar compiles decides. SQLite, which has
 * no network to cross, and engines without a query here are asked through
 * Laravel.
 *
 * Foreign keys come one row per column, unlike Laravel's lists, which the
 * server cuts at group_concat_max_len and which split a name at its commas,
 * on every engine. SQLite is therefore asked here for its keys too.
 * MySQL's join also compares the table, as not every release of Laravel does:
 * MariaDB 12 lets two tables share a key name. It compares the bytes too, since
 * the catalog takes table names such as "a" and "á" for one.
 *
 * An instance serves one dump, and remembers what it has read.
 *
 * @phpstan-type ReportedColumn array{name: string, type_name: string, type: string, collation: ?string, nullable: bool, default: mixed, auto_increment: bool, comment: ?string, generation: ?array{type: ?string, expression: ?string}}
 * @phpstan-type ReportedKey array{name: ?string, columns: list<string>, foreign_schema: ?string, foreign_table: string, foreign_columns: list<string>, on_update: ?string, on_delete: ?string}
 */
final class TableListing
{
    private const string POSTGRES_COLUMNS = <<<'SQL'
        select c.relname as phema_table, a.attname as name, t.typname as type_name,
            format_type(a.atttypid, a.atttypmod) as type,
            (select tc.collcollate from pg_catalog.pg_collation tc where tc.oid = a.attcollation) as collation,
            not a.attnotnull as nullable,
            (select pg_get_expr(adbin, adrelid) from pg_attrdef where c.oid = pg_attrdef.adrelid and pg_attrdef.adnum = a.attnum) as default,
            a.attgenerated as generated, col_description(c.oid, a.attnum) as comment
        from pg_attribute a, pg_class c, pg_type t, pg_namespace n
        where c.relkind in ('r', 'p') and n.nspname = current_schema() and a.attnum > 0
            and a.attrelid = c.oid and a.atttypid = t.oid and n.oid = c.relnamespace
        order by c.relname, a.attnum
        SQL;

    private const string POSTGRES_FOREIGN_KEYS = <<<'SQL'
        select tc.relname as phema_table, c.conname as name,
            la.attname as phema_column, fn.nspname as foreign_schema, fc.relname as foreign_table,
            fa.attname as phema_foreign_column,
            c.confupdtype as on_update, c.confdeltype as on_delete
        from pg_constraint c
        join pg_class tc on c.conrelid = tc.oid
        join pg_namespace tn on tn.oid = tc.relnamespace
        join pg_class fc on c.confrelid = fc.oid
        join pg_namespace fn on fn.oid = fc.relnamespace
        join lateral unnest(c.conkey) with ordinality as conseq(num, ord) on true
        join pg_attribute la on la.attrelid = c.conrelid and la.attnum = conseq.num
        join pg_attribute fa on fa.attrelid = c.confrelid and fa.attnum = c.confkey[conseq.ord]
        where c.contype = 'f' and tn.nspname = current_schema()
        order by tc.relname, c.conname, conseq.ord
        SQL;

    private const string MYSQL_COLUMNS = <<<'SQL'
        select table_name as phema_table, column_name as `name`, data_type as `type_name`, column_type as `type`,
            collation_name as `collation`, is_nullable as `nullable`, column_default as `default`,
            column_comment as `comment`, generation_expression as `expression`, extra as `extra`
        from information_schema.columns where table_schema = schema()
        order by table_name, ordinal_position
        SQL;

    private const string MARIADB_CHECKS = <<<'SQL'
        select table_name as phema_table, check_clause as `clause`
        from information_schema.check_constraints where constraint_schema = schema()
        SQL;

    private const string MYSQL_FOREIGN_KEYS = <<<'SQL'
        select kc.table_name as phema_table, kc.constraint_name as `name`,
            kc.column_name as `phema_column`,
            kc.referenced_table_schema as `foreign_schema`,
            kc.referenced_table_name as `foreign_table`,
            kc.referenced_column_name as `phema_foreign_column`,
            rc.update_rule as `on_update`,
            rc.delete_rule as `on_delete`
        from information_schema.key_column_usage kc join information_schema.referential_constraints rc
        on kc.constraint_schema = rc.constraint_schema and kc.constraint_name = rc.constraint_name
            and kc.table_name = rc.table_name and binary kc.table_name = binary rc.table_name
        where kc.table_schema = schema() and kc.referenced_table_name is not null and rc.constraint_schema = schema()
        order by kc.table_name, kc.constraint_name, kc.ordinal_position
        SQL;

    private const string SQLITE_FOREIGN_KEYS = <<<'SQL'
        select id as `name`, `from` as `phema_column`, 'main' as `foreign_schema`, `table` as `foreign_table`,
            `to` as `phema_foreign_column`, on_update, on_delete
        from pragma_foreign_key_list(?, 'main') order by id, seq
        SQL;

    /** @var ?array<array-key, list<array<string, mixed>>> By the table's name in the database. */
    private ?array $columns = null;

    /** @var ?array<array-key, list<array{row: array<string, mixed>, columns: list<string>, foreign_columns: list<string>}>> By the table's name in the database. */
    private ?array $foreignKeys = null;

    public function __construct(private readonly Connection $connection) {}

    /**
     * @param  string  $table  Without the connection prefix.
     * @return list<ReportedColumn>
     */
    public function columns(string $table): array
    {
        $this->columns ??= match ($this->connection->getDriverName()) {
            'pgsql' => $this->byTable(self::POSTGRES_COLUMNS),
            'mysql', 'mariadb' => $this->mySqlColumns(),
            default => null,
        };

        if ($this->columns === null) {
            return $this->connection->getSchemaBuilder()->getColumns($table);
        }

        return $this->connection->getPostProcessor()->processColumns($this->rowsOf($this->columns, $table));
    }

    /**
     * @param  string  $table  Without the connection prefix.
     * @return list<ReportedKey>
     */
    public function foreignKeys(string $table): array
    {
        $driver = $this->connection->getDriverName();

        $this->foreignKeys ??= match ($driver) {
            'pgsql' => $this->keysByTable(self::POSTGRES_FOREIGN_KEYS),
            'mysql', 'mariadb' => $this->keysByTable(self::MYSQL_FOREIGN_KEYS),
            default => null,
        };

        if ($driver === 'sqlite') {
            $keys = $this->sqliteKeys($this->connection->getTablePrefix().$table);
        } elseif ($this->foreignKeys === null) {
            return $this->connection->getSchemaBuilder()->getForeignKeys($table);
        } else {
            $keys = $this->rowsOf($this->foreignKeys, $table);
        }

        // The processor gets no lists to split: the names replace what it makes of them.
        return array_map(
            fn (array $reported, array $key): array => [...$reported, 'columns' => $key['columns'], 'foreign_columns' => $key['foreign_columns']],
            $this->connection->getPostProcessor()->processForeignKeys(array_column($keys, 'row')),
            $keys,
        );
    }

    /**
     * @template TRow
     *
     * @param  array<array-key, list<TRow>>  $tables  By name in the database.
     * @param  string  $table  Without the connection prefix.
     * @return list<TRow>
     */
    private function rowsOf(array $tables, string $table): array
    {
        $name = $this->connection->getTablePrefix().$table;
        $names = ServerNames::of($this->connection);

        if (isset($tables[$name]) || ! $names->folds()) {
            return $tables[$name] ?? [];
        }

        // The server need not spell the prefix as the config does.
        foreach ($tables as $reported => $rows) {
            if ($names->same((string) $reported, $name)) {
                return $rows;
            }
        }

        return [];
    }

    /**
     * Newer releases report MariaDB's JSON, a longtext with a check, as "json".
     * Their test for it is made here: inside the query the server reads all
     * checks again for every column.
     *
     * @return array<array-key, list<array<string, mixed>>>
     */
    private function mySqlColumns(): array
    {
        $tables = $this->byTable(self::MYSQL_COLUMNS);

        if (! str_contains($this->grammar()->compileColumns(null, 'phema'), 'json_valid')) {
            return $tables;
        }

        $checks = [];

        foreach ($this->byTable(self::MARIADB_CHECKS) as $table => $rows) {
            foreach ($rows as $row) {
                // The catalog compares without regard to case.
                if (is_string($row['clause'])) {
                    $checks[$table][mb_strtolower($row['clause'])] = true;
                }
            }
        }

        foreach ($checks as $table => $clauses) {
            $tables[$table] = array_map(function (array $column) use ($clauses): array {
                $name = is_string($column['name']) ? str_replace('`', '``', $column['name']) : '';

                return $column['type_name'] === 'longtext' && isset($clauses[mb_strtolower("json_valid(`{$name}`)")])
                    ? [...$column, 'type_name' => 'json', 'type' => 'json']
                    : $column;
            }, $tables[$table] ?? []);
        }

        return $tables;
    }

    private function grammar(): Grammar
    {
        // The connection has none before it has built a schema builder.
        $this->connection->getSchemaBuilder();

        return $this->connection->getSchemaGrammar();
    }

    /**
     * @param  string  $query  One row per column of a key, in the key's order.
     * @return array<array-key, list<array{row: array<string, mixed>, columns: list<string>, foreign_columns: list<string>}>>
     */
    private function keysByTable(string $query): array
    {
        $tables = [];

        foreach ($this->byTable($query) as $table => $rows) {
            $tables[$table] = $this->keys($rows);
        }

        return $tables;
    }

    /**
     * SQLite names no key and lists one table's at a time.
     *
     * @return list<array{row: array<string, mixed>, columns: list<string>, foreign_columns: list<string>}>
     */
    private function sqliteKeys(string $table): array
    {
        $rows = array_map($this->attributes(...), array_values($this->connection->selectFromWriteConnection(self::SQLITE_FOREIGN_KEYS, [$table])));
        // NULL where a key names no column, and where PDO turns empty strings into NULL.
        $keys = $this->keys(array_map(fn (array $row): array => [...$row, 'phema_foreign_column' => $row['phema_foreign_column'] ?? ''], $rows));

        // "references users" names no columns, which Laravel reports as one empty name.
        return array_map(
            fn (array $key): array => array_filter($key['foreign_columns'], fn (string $column): bool => $column !== '') === []
                ? [...$key, 'foreign_columns' => ['']]
                : $key,
            $keys,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $rows  Of one table, each key's in its order.
     * @return list<array{row: array<string, mixed>, columns: list<string>, foreign_columns: list<string>}>
     */
    private function keys(array $rows): array
    {
        $keys = [];

        foreach ($rows as $row) {
            $name = is_int($row['name']) ? (string) $row['name'] : $this->text($row, 'name');
            $keys[$name] ??= ['row' => [...$row, 'columns' => '', 'foreign_columns' => ''], 'columns' => [], 'foreign_columns' => []];
            $keys[$name]['columns'][] = $this->text($row, 'phema_column');
            $keys[$name]['foreign_columns'][] = $this->text($row, 'phema_foreign_column');
        }

        return array_values($keys);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function text(array $row, string $column): string
    {
        $value = $row[$column] ?? null;

        return is_string($value) ? $value : throw new UnexpectedValueException("The catalog value [{$column}] is not a string.");
    }

    /**
     * @return array<array-key, list<array<string, mixed>>>
     */
    private function byTable(string $query): array
    {
        $tables = [];

        foreach ($this->connection->selectFromWriteConnection($query) as $row) {
            $attributes = $this->attributes($row);
            $tables[$this->text($attributes, 'phema_table')][] = $attributes;
        }

        return $tables;
    }

    /**
     * A row is an object or an array, as the application has set PDO's fetch
     * mode; Laravel's processors take both.
     *
     * @return array<string, mixed>
     */
    private function attributes(mixed $row): array
    {
        $attributes = [];

        foreach ((array) $row as $column => $value) {
            $attributes[(string) $column] = $value;
        }

        return $attributes;
    }
}
