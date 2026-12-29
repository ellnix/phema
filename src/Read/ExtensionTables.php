<?php

declare(strict_types=1);

namespace Phema\Read;

use Illuminate\Database\Connection;

/**
 * The tables that an extension owns. Schema::getTables() lists them on Laravel
 * 12, so the reader skips them, and the loader's guard does not let them block
 * a load: PostGIS alone would otherwise stop every one.
 */
final class ExtensionTables
{
    /**
     * Names are as Schema::getTables() gives them, with any connection prefix.
     * A failed query throws.
     *
     * @return list<string> Those of the current schema; none unless the driver is pgsql.
     */
    public function in(Connection $connection): array
    {
        if ($connection->getDriverName() !== 'pgsql') {
            return [];
        }

        $rows = $connection->selectFromWriteConnection(
            'select c.relname as name from pg_class c join pg_namespace n on n.oid = c.relnamespace '
            ."where c.relkind in ('r', 'p') and n.nspname = current_schema() and exists (select 1 from pg_depend d "
            ."where d.classid = 'pg_class'::regclass and d.objid = c.oid and d.deptype = 'e') order by c.relname"
        );

        return array_values(array_filter(array_column($rows, 'name'), is_string(...)));
    }
}
