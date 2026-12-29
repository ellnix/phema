<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Phema\Read\ExtensionTables;

it('finds none without asking an engine that has no extensions', function (string $driver) {
    $connection = new Connection(fn () => throw new LogicException('No query expected.'), '', '', ['driver' => $driver]);

    expect((new ExtensionTables)->in($connection))->toBe([]);
})->with(['sqlite', 'mysql', 'mariadb', 'sqlsrv']);
