<?php

declare(strict_types=1);

namespace Phema;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use Phema\Read\Inspector;
use Phema\Read\MySqlInspector;
use Phema\Read\PostgresInspector;
use Phema\Read\SqliteInspector;
use Phema\Read\SqlServerInspector;
use Phema\Translate\MySqlTypes;
use Phema\Translate\PostgresTypes;
use Phema\Translate\SqliteTypes;
use Phema\Translate\SqlServerTypes;
use Phema\Translate\TypeMap;

/**
 * Finds the classes that know a connection's engine.
 */
final readonly class Engines
{
    /** @var array<string, array{class-string<Inspector>, class-string<TypeMap>}> By driver name. */
    private const array CLASSES = [
        'pgsql' => [PostgresInspector::class, PostgresTypes::class],
        'sqlite' => [SqliteInspector::class, SqliteTypes::class],
        'mysql' => [MySqlInspector::class, MySqlTypes::class],
        'mariadb' => [MySqlInspector::class, MySqlTypes::class],
        'sqlsrv' => [SqlServerInspector::class, SqlServerTypes::class],
    ];

    /**
     * @param  array<string, array{class-string<Inspector>, class-string<TypeMap>}>  $classes
     */
    public function __construct(
        private array $classes = self::CLASSES,
    ) {}

    /**
     * @param  ?ServerNames  $names  The dump's, to ask the server once.
     */
    public function inspector(Connection $connection, ?ServerNames $names = null): Inspector
    {
        [$class] = $this->classes($connection);

        return match ($class) {
            MySqlInspector::class => new MySqlInspector($names),
            SqlServerInspector::class => new SqlServerInspector($names),
            default => new $class,
        };
    }

    /**
     * The type map is given the connection, because server versions differ in
     * what a type means.
     */
    public function typeMap(Connection $connection): TypeMap
    {
        [, $class] = $this->classes($connection);

        return new $class($connection);
    }

    /**
     * @return array{class-string<Inspector>, class-string<TypeMap>}
     */
    private function classes(Connection $connection): array
    {
        $driver = $connection->getDriverName();

        return $this->classes[$driver]
            ?? throw new InvalidArgumentException("Phema does not support the [{$driver}] database driver.");
    }
}
