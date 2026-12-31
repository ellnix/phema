<?php

declare(strict_types=1);

namespace Phema\Read;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Grammars\Grammar;

/**
 * What Schema::getColumns() and getForeignKeys() report, for all tables of the
 * current schema in one query each: asking table by table costs two round trips
 * per table. The queries are Laravel's, without the filter on one table, and
 * the rows go through Laravel's processor. Where Laravel releases ask
 * differently, what the installed grammar compiles decides. SQLite, which has
 * no network to cross, and engines without a query here are asked through
 * Laravel.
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

    /** The placeholders stand for the type's name and the type. */
    private const string MYSQL_COLUMNS = <<<'SQL'
        select c.table_name as phema_table, c.column_name as `name`, %s as `type_name`, %s as `type`,
            c.collation_name as `collation`, c.is_nullable as `nullable`, c.column_default as `default`,
            c.column_comment as `comment`, c.generation_expression as `expression`, c.extra as `extra`
        from information_schema.columns c where c.table_schema = schema()
        order by c.table_name, c.ordinal_position
        SQL;

    /**
     * What newer releases report as "json" on MariaDB, which stores it as
     * longtext. Binary, since the catalog takes "a" and "A" for one table.
     */
    private const string MARIADB_IS_JSON = <<<'SQL'
        c.data_type = 'longtext' and exists (select 1 from information_schema.check_constraints k
            where k.constraint_schema = schema() and k.table_name = c.table_name and binary k.table_name = binary c.table_name
                and k.check_clause = concat('json_valid(`', replace(c.column_name, '`', '``'), '`)'))
        SQL;

    /** The placeholder stands for what newer releases add to the join. */
    private const string MYSQL_FOREIGN_KEYS = <<<'SQL'
        select kc.table_name as phema_table, kc.constraint_name as `name`,
            group_concat(kc.column_name order by kc.ordinal_position) as `columns`,
            kc.referenced_table_schema as `foreign_schema`,
            kc.referenced_table_name as `foreign_table`,
            group_concat(kc.referenced_column_name order by kc.ordinal_position) as `foreign_columns`,
            rc.update_rule as `on_update`,
            rc.delete_rule as `on_delete`
        from information_schema.key_column_usage kc join information_schema.referential_constraints rc
        on kc.constraint_schema = rc.constraint_schema and kc.constraint_name = rc.constraint_name %s
        where kc.table_schema = schema() and kc.referenced_table_name is not null and rc.constraint_schema = schema()
        group by kc.table_name, binary kc.table_name, kc.constraint_name, kc.referenced_table_schema,
            kc.referenced_table_name, rc.update_rule, rc.delete_rule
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
        $this->columns ??= match ($this->connection->getDriverName()) {
            'pgsql' => $this->byTable(self::POSTGRES_COLUMNS),
            'mysql', 'mariadb' => $this->byTable($this->mySqlColumns()),
            default => null,
        };

        if ($this->columns === null) {
            return $this->connection->getSchemaBuilder()->getColumns($table);
        }

        return $this->connection->getPostProcessor()->processColumns($this->columns[$this->connection->getTablePrefix().$table] ?? []);
    }

    /**
     * @param  string  $table  Without the connection prefix.
     * @return list<ReportedKey>
     */
    public function foreignKeys(string $table): array
    {
        $this->foreignKeys ??= match ($this->connection->getDriverName()) {
            'pgsql' => $this->byTable(self::POSTGRES_FOREIGN_KEYS),
            'mysql', 'mariadb' => $this->byTable($this->mySqlForeignKeys()),
            default => null,
        };

        if ($this->foreignKeys === null) {
            return $this->connection->getSchemaBuilder()->getForeignKeys($table);
        }

        return $this->connection->getPostProcessor()->processForeignKeys($this->foreignKeys[$this->connection->getTablePrefix().$table] ?? []);
    }

    private function mySqlColumns(): string
    {
        $json = str_contains($this->grammar()->compileColumns(null, 'phema'), 'json_valid');

        return sprintf(
            self::MYSQL_COLUMNS,
            $json ? 'if('.self::MARIADB_IS_JSON.", 'json', c.data_type)" : 'c.data_type',
            $json ? 'if('.self::MARIADB_IS_JSON.", 'json', c.column_type)" : 'c.column_type',
        );
    }

    /**
     * Without the table in the join, as older releases have it, keys of one
     * name in two tables are mixed up. That is kept, to report what they do.
     */
    private function mySqlForeignKeys(): string
    {
        $byTable = str_contains($this->grammar()->compileForeignKeys(null, 'phema'), 'rc.table_name');

        return sprintf(self::MYSQL_FOREIGN_KEYS, $byTable ? 'and kc.table_name = rc.table_name and binary kc.table_name = binary rc.table_name' : '');
    }

    private function grammar(): Grammar
    {
        // The connection has none before it has built a schema builder.
        $this->connection->getSchemaBuilder();

        return $this->connection->getSchemaGrammar();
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
