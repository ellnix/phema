<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Phema\Engines;
use Phema\Read\MySqlInspector;
use Phema\Read\PostgresInspector;
use Phema\Read\SqliteInspector;
use Phema\Read\SqlServerInspector;
use Phema\Translate\MySqlTypes;
use Phema\Translate\PostgresTypes;
use Phema\Translate\SqliteTypes;
use Phema\Translate\SqlServerTypes;

/**
 * SQL Server registered for a test, which users get with the release that
 * supports it.
 */
final class SqlServerEngine
{
    public static function register(): void
    {
        app()->instance(Engines::class, new Engines([
            'sqlsrv' => [SqlServerInspector::class, SqlServerTypes::class],
            'pgsql' => [PostgresInspector::class, PostgresTypes::class],
            'sqlite' => [SqliteInspector::class, SqliteTypes::class],
            'mysql' => [MySqlInspector::class, MySqlTypes::class],
            'mariadb' => [MySqlInspector::class, MySqlTypes::class],
        ]));
    }
}
