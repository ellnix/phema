<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Phema\Dump\Dumper;
use Phema\Dump\SchemaFile;
use Phema\Load\Loader;
use Phema\Model\Database;
use Phema\Read\MySqlInspector;
use Phema\Read\SchemaReader;
use Phema\Translate\Ignore;
use Phema\Translate\MySqlTypes;
use Phema\Translate\Translation;
use Phema\Translate\Translator;
use PHPUnit\Framework\Assert;

/**
 * What the MySQL and MariaDB tests share. "maria-on-mysql" is a MariaDB server
 * reached through the mysql driver.
 */
final class MySql
{
    /**
     * @return list<string> The variants this run can reach.
     */
    public static function variants(): array
    {
        $run = Engines::only('mysql', 'mariadb')->run;

        return in_array('mariadb', $run, true) ? [...$run, 'maria-on-mysql'] : $run;
    }

    /**
     * @param  callable(MySqlConnection, MySqlConnection): void  $test  Two empty databases of one server.
     * @param  array<string, mixed>  $config
     */
    public static function onDatabases(string $variant, callable $test, array $config = []): void
    {
        $engine = $variant === 'mysql' ? 'mysql' : 'mariadb';
        $databases = [];

        try {
            $connections = [];

            $settings = $variant === 'maria-on-mysql' ? [...$config, 'driver' => 'mysql'] : $config;

            foreach (['a', 'b'] as $which) {
                $database = $databases[] = TestDatabase::fresh($engine, $which, $settings);
                $connections[] = self::connection($database->connection);
            }

            $test($connections[0], $connections[1]);
        } finally {
            TestDatabase::dropAll($databases);
        }
    }

    public static function connection(string $name): MySqlConnection
    {
        $connection = DB::connection($name);

        return $connection instanceof MySqlConnection
            ? $connection
            : throw new LogicException("Connection [{$name}] is not MySQL or MariaDB.");
    }

    public static function onPrefix(MySqlConnection $connection, string $prefix): MySqlConnection
    {
        $name = (string) $connection->getName();
        config(["database.connections.{$name}.prefix" => $prefix]);
        DB::purge($name);

        return self::connection($name);
    }

    public static function atLeast(MySqlConnection $connection, string $version): bool
    {
        return version_compare($connection->getServerVersion(), $version, '>=');
    }

    public static function snapshotOfTable(MySqlConnection $connection, string $table): string
    {
        $row = array_values((array) $connection->selectOne('show create table `'.$table.'`'));

        return is_string($row[1] ?? null) ? $row[1] : throw new LogicException("No definition of [{$table}].");
    }

    public static function read(MySqlConnection $connection): Database
    {
        return (new SchemaReader)->read($connection, new MySqlInspector, 'migrations');
    }

    public static function translate(MySqlConnection $connection): Translation
    {
        return (new Translator)->translate(self::read($connection), new MySqlTypes($connection), new Ignore([]), $connection->getDriverName());
    }

    /**
     * Dumps A, loads the file into B and dumps B.
     *
     * @return array{string, string} Both files.
     */
    public static function roundTrip(MySqlConnection $a, MySqlConnection $b): array
    {
        $path = sys_get_temp_dir().'/'.Engines::databaseName('a').'.mysql.php';
        config(['phema.schema_file' => $path, 'phema.dumps_enabled' => true]);

        try {
            app(Dumper::class)->dump($a);
            $first = (string) file_get_contents($path);
            app(Loader::class)->load($b, app(SchemaFile::class)->load());
            app(Dumper::class)->dump($b);

            return [$first, (string) file_get_contents($path)];
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * That B is what a dump of A has to load as.
     */
    public static function assertLoadedAs(MySqlConnection $a, MySqlConnection $b): void
    {
        Assert::assertSame(
            MySqlSnapshot::expected(MySqlSnapshot::of($a), $a->isMaria()),
            MySqlSnapshot::of($b),
        );
    }
}
