<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Phema\Engines;
use Phema\Tests\Support\FakeInspector;
use Phema\Tests\Support\FakeTypeMap;

function connectionFor(string $driver): Connection
{
    return new Connection(fn () => new PDO('sqlite::memory:'), '', '', ['driver' => $driver]);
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
