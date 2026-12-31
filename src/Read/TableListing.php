<?php

declare(strict_types=1);

namespace Phema\Read;

use Illuminate\Database\Connection;

/**
 * What Schema::getColumns() and getForeignKeys() report, for all tables of the
 * current schema in one query each: asking table by table costs two round trips
 * per table. The queries are Laravel's, without the filter on one table, and
 * the rows go through Laravel's processor. SQLite, which has no network to
 * cross, and engines without a query here are asked through Laravel.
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
            string_agg(la.attname, ',' order by conseq.ord) as columns,
            fn.nspname as foreign_schema, fc.relname as foreign_table,
            string_agg(fa.attname, ',' order by conseq.ord) as foreign_columns,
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
        group by tc.relname, c.conname, fn.nspname, fc.relname, c.confupdtype, c.confdeltype
        order by tc.relname, c.conname
        SQL;

    /** @var ?array<array-key, list<array<string, mixed>>> By the table's name in the database. */
    private ?array $columns = null;

    /** @var ?array<array-key, list<array<string, mixed>>> By the table's name in the database. */
    private ?array $foreignKeys = null;

    public function __construct(private readonly Connection $connection) {}

    /**
     * @param  string  $table  Without the connection prefix.
     * @return list<ReportedColumn>
     */
    public function columns(string $table): array
    {
        if ($this->connection->getDriverName() !== 'pgsql') {
            return $this->connection->getSchemaBuilder()->getColumns($table);
        }

        $this->columns ??= $this->byTable(self::POSTGRES_COLUMNS);

        return $this->connection->getPostProcessor()->processColumns($this->columns[$this->connection->getTablePrefix().$table] ?? []);
    }

    /**
     * @param  string  $table  Without the connection prefix.
     * @return list<ReportedKey>
     */
    public function foreignKeys(string $table): array
    {
        if ($this->connection->getDriverName() !== 'pgsql') {
            return $this->connection->getSchemaBuilder()->getForeignKeys($table);
        }

        $this->foreignKeys ??= $this->byTable(self::POSTGRES_FOREIGN_KEYS);

        return $this->connection->getPostProcessor()->processForeignKeys($this->foreignKeys[$this->connection->getTablePrefix().$table] ?? []);
    }

    /**
     * @return array<array-key, list<array<string, mixed>>>
     */
    private function byTable(string $query): array
    {
        $tables = [];

        /** @var list<object{phema_table: string}> $rows */
        $rows = $this->connection->selectFromWriteConnection($query);

        foreach ($rows as $row) {
            $attributes = [];

            foreach (get_object_vars($row) as $column => $value) {
                $attributes[(string) $column] = $value;
            }

            $tables[$row->phema_table][] = $attributes;
        }

        return $tables;
    }
}
