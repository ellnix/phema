<?php

declare(strict_types=1);

namespace Phema\Read;

use Illuminate\Database\Connection;

/**
 * The tables that an extension owns. Schema::getTables() lists them on older
 * Laravel 12 releases, so the reader skips them, and the loader's guard does
 * not let them block a load: PostGIS alone would otherwise stop every one.
 */
final class ExtensionTables
{
    /**
     * Every schema of the search path is covered, since the reader reports
     * the tables there and an extension often has a schema of its own. Names
     * are qualified, with any connection prefix: compare them with the
     * "schema_qualified_name" of Schema::getTables(). A failed query throws.
     *
     * @return list<string> As "schema.table"; none unless the driver is pgsql.
     */
    public function in(Connection $connection): array
    {
        return $this->relations($connection, ['r', 'p']);
    }

    /**
     * The views that an extension owns, named likewise.
     *
     * @return list<string>
     */
    public function views(Connection $connection): array
    {
        return $this->relations($connection, ['v']);
    }

    /**
     * @param  list<'r'|'p'|'v'>  $kinds  As pg_class.relkind has them.
     * @return list<string>
     */
    private function relations(Connection $connection, array $kinds): array
    {
        if ($connection->getDriverName() !== 'pgsql') {
            return [];
        }

        $kinds = implode(', ', array_map(static fn (string $kind): string => "'{$kind}'", $kinds));
        $rows = $connection->selectFromWriteConnection(
            "select n.nspname || '.' || c.relname as name from pg_class c join pg_namespace n on n.oid = c.relnamespace "
            ."where c.relkind in ({$kinds}) and n.nspname = any(current_schemas(false)) and exists (select 1 from pg_depend d "
            ."where d.classid = 'pg_class'::regclass and d.objid = c.oid and d.deptype = 'e') order by 1"
        );

        return array_values(array_filter(array_column($rows, 'name'), is_string(...)));
    }
}
