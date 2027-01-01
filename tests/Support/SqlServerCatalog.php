<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Phema\Model\Problem;
use Phema\Read\SqlServerInspector;

/**
 * SQL Server databases made from raw DDL, in which "GO" separates batches.
 */
final class SqlServerCatalog
{
    /**
     * @param  Closure(Connection, TestDatabase): void  $test
     * @param  array<string, mixed>  $settings
     */
    public static function with(string $ddl, Closure $test, array $settings = []): void
    {
        $database = TestDatabase::fresh('sqlsrv', 'a', $settings);

        try {
            $connection = DB::connection($database->connection);
            Ddl::run($connection, $ddl);
            $test($connection, $database);
        } finally {
            $database->drop();
        }
    }

    /**
     * @return list<string> The keys of what the inspector reports, sorted.
     */
    public static function problemKeys(Connection $connection): array
    {
        $keys = array_map(fn (Problem $problem): string => $problem->key(), (new SqlServerInspector)->problems($connection));
        sort($keys);

        return $keys;
    }
}
