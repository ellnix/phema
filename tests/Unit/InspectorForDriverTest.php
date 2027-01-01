<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\MySqlConnection;
use Phema\Engines;
use Phema\Read\MySqlInspector;
use Phema\Read\PostgresInspector;
use Phema\Read\SqliteInspector;
use Phema\Read\SqlServerInspector;
use Phema\Tests\Support\FakeInspector;
use Phema\Tests\Support\FakeTypeMap;
use Phema\Translate\MySqlTypes;
use Phema\Translate\PostgresTypes;
use Phema\Translate\SqliteTypes;
use Phema\Translate\SqlServerTypes;

function connectionFor(string $driver): Connection
{
    // The type maps of MySQL and MariaDB ask the connection which server it is.
    $class = match ($driver) {
        'mysql' => MySqlConnection::class,
        'mariadb' => MariaDbConnection::class,
        default => Connection::class,
    };

    return new $class(fn () => new PDO('sqlite::memory:'), '', '', ['driver' => $driver]);
}

it('finds the classes registered for the driver', function (string $driver) {
    $engines = new Engines([$driver => [FakeInspector::class, FakeTypeMap::class]]);
    $connection = connectionFor($driver);

    $types = $engines->typeMap($connection);

    expect($engines->inspector($connection))->toBeInstanceOf(FakeInspector::class)
        ->and($types)->toBeInstanceOf(FakeTypeMap::class)
        ->and($types instanceof FakeTypeMap ? $types->connection : null)->toBe($connection);
})->with(['sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv']);

it('says which driver it does not support', function (string $method) {
    (new Engines)->{$method}(connectionFor('oracle'));
})->with(['inspector', 'typeMap'])
    ->throws(InvalidArgumentException::class, 'Phema does not support the [oracle] database driver.');

it('ships the classes of each engine it supports', function (string $driver) {
    $engines = new Engines;
    [$inspector, $types] = match ($driver) {
        'sqlite' => [SqliteInspector::class, SqliteTypes::class],
        'mysql', 'mariadb' => [MySqlInspector::class, MySqlTypes::class],
        'pgsql' => [PostgresInspector::class, PostgresTypes::class],
        'sqlsrv' => [SqlServerInspector::class, SqlServerTypes::class],
        default => throw new LogicException("No classes expected for {$driver}."),
    };

    expect($engines->inspector(connectionFor($driver)))->toBeInstanceOf($inspector)
        ->and($engines->typeMap(connectionFor($driver)))->toBeInstanceOf($types);
})->with(['sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv']);
