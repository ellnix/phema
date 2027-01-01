<?php

declare(strict_types=1);

use Phema\Tests\Support\EnginePlan;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\EngineSelection;
use Phema\Tests\Support\VersionExpectations;

/**
 * @param  array<string, string|false>  $env
 * @param  callable(string): ?string  $connectionError
 */
function planFor(array $env, callable $connectionError): EnginePlan
{
    return (new EngineSelection($env))->plan($connectionError);
}

test('a local run requires SQLite, probes the other engines and skips unreachable ones with a start command', function () {
    $probed = [];

    $plan = planFor(
        ['PHEMA_TEST_ENGINES' => false, 'CI' => false],
        function (string $engine) use (&$probed): ?string {
            $probed[] = $engine;

            return $engine === 'sqlite' ? null : 'Connection refused';
        },
    );

    expect($plan->run)->toBe(['sqlite'])
        ->and($plan->skip)->toHaveKeys(['mysql', 'mariadb', 'pgsql', 'sqlsrv'])
        ->and($probed)->toBe(['sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv'])
        ->and($plan->skip['mysql'])->toContain('Connection refused')
        ->and($plan->skip['mysql'])->toContain('docker compose up -d --wait mysql')
        ->and($plan->skip['mariadb'])->toContain('docker compose up -d --wait mariadb')
        ->and($plan->skip['pgsql'])->toContain('docker compose up -d --wait postgres')
        ->and($plan->skip['sqlsrv'])->toContain('docker compose up -d --wait sqlserver');
});

test('a local run without the variable runs reachable engines and skips only unreachable ones', function () {
    $probed = [];

    $plan = planFor(
        ['PHEMA_TEST_ENGINES' => false, 'CI' => false],
        function (string $engine) use (&$probed): ?string {
            $probed[] = $engine;

            return in_array($engine, ['sqlite', 'mysql', 'pgsql'], true) ? null : 'Service starting';
        },
    );

    expect($plan->run)->toBe(['sqlite', 'mysql', 'pgsql'])
        ->and($plan->skip)->toHaveKeys(['mariadb', 'sqlsrv'])
        ->and($probed)->toBe(['sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv'])
        ->and($plan->skip['mariadb'])->toContain('Service starting')
        ->and($plan->skip['mariadb'])->toContain('docker compose up -d --wait mariadb');
});

test('a skipped engine is not said to need starting where PHP cannot talk to it', function (string $engine, string $error, string $remedy) {
    $plan = planFor(
        ['PHEMA_TEST_ENGINES' => false, 'CI' => false],
        fn (string $probed): ?string => $probed === $engine ? $error : null,
    );

    expect($plan->skip[$engine])->toBe("{$engine} is not reachable: {$error}. {$remedy}");
})->with([
    'no PDO driver for SQL Server' => ['sqlsrv', 'could not find driver', 'Install the PHP extension pdo_sqlsrv.'],
    'no PDO driver for MariaDB' => ['mariadb', 'could not find driver', 'Install the PHP extension pdo_mysql.'],
    'no ODBC driver' => [
        'sqlsrv',
        'SQLSTATE[IMSSP]: This extension requires the Microsoft ODBC Driver for SQL Server to communicate with SQL Server.',
        'Install msodbcsql18, which pdo_sqlsrv does not bring.',
    ],
]);

test('a local run fails when SQLite is missing and keeps the driver error', function () {
    expect(fn () => planFor(
        ['PHEMA_TEST_ENGINES' => false, 'CI' => false],
        fn (string $engine): string => 'could not find driver',
    ))->toThrow(RuntimeException::class, 'could not find driver');
});

test('a listed engine runs and unlisted engines do not run', function () {
    $probed = [];

    $plan = planFor(
        ['PHEMA_TEST_ENGINES' => 'mysql', 'CI' => false],
        function (string $engine) use (&$probed): ?string {
            $probed[] = $engine;

            return $engine === 'mysql' ? null : 'Connection refused';
        },
    );

    expect($plan->run)->toBe(['mysql'])
        ->and($plan->skip)->toBe([])
        ->and($probed)->toBe(['mysql']);
});

test('a local run fails when a listed engine is unreachable and keeps the error', function () {
    expect(fn () => planFor(
        ['PHEMA_TEST_ENGINES' => 'pgsql', 'CI' => false],
        fn (string $engine): string => 'password authentication failed',
    ))->toThrow(RuntimeException::class, 'password authentication failed');
});

test('the variable accepts a trimmed comma-separated list without duplicates', function () {
    $plan = planFor(
        ['PHEMA_TEST_ENGINES' => ' mysql , pgsql , mysql ', 'CI' => false],
        fn (string $engine): ?string => in_array($engine, ['mysql', 'pgsql'], true) ? null : 'Connection refused',
    );

    expect($plan->run)->toBe(['mysql', 'pgsql'])
        ->and($plan->skip)->toBe([]);
});

test('an unknown or empty engine list fails', function (string $value) {
    expect(fn () => planFor(
        ['PHEMA_TEST_ENGINES' => $value, 'CI' => false],
        fn (string $engine): ?string => null,
    ))->toThrow(RuntimeException::class);
})->with([
    'unknown engine' => 'oracle',
    'empty list' => '',
    'only commas' => ' , ',
]);

test('CI fails when the variable is not set', function () {
    expect(fn () => planFor(
        ['PHEMA_TEST_ENGINES' => false, 'CI' => 'true'],
        fn (string $engine): ?string => null,
    ))->toThrow(RuntimeException::class, 'PHEMA_TEST_ENGINES must be set');
});

test('CI runs only the listed engines and never skips', function () {
    $probed = [];

    $plan = planFor(
        ['PHEMA_TEST_ENGINES' => 'sqlite,mariadb', 'CI' => 'true'],
        function (string $engine) use (&$probed): ?string {
            $probed[] = $engine;

            return in_array($engine, ['sqlite', 'mariadb'], true) ? null : 'Connection refused';
        },
    );

    expect($plan->run)->toBe(['sqlite', 'mariadb'])
        ->and($plan->skip)->toBe([])
        ->and($probed)->toBe(['sqlite', 'mariadb']);
});

test('CI fails when a listed engine is unreachable and keeps the error', function () {
    expect(fn () => planFor(
        ['PHEMA_TEST_ENGINES' => 'mysql', 'CI' => 'true'],
        fn (string $engine): string => 'Access denied for user',
    ))->toThrow(RuntimeException::class, 'Access denied for user');
});

test('requesting an unknown or empty engine list throws', function () {
    expect(fn () => Engines::only('postgres'))->toThrow(InvalidArgumentException::class, 'Unknown engine [postgres]');
    expect(fn () => Engines::only())->toThrow(InvalidArgumentException::class, 'At least one engine name is required');

    expect(fn () => (new VersionExpectations([]))->serverVersion('postgres'))
        ->toThrow(InvalidArgumentException::class, 'Unknown engine [postgres]');
});

test('CI requires the Laravel and server version expectations', function () {
    $expectations = new VersionExpectations(['CI' => 'true']);

    expect(fn () => $expectations->laravelMajor())->toThrow(RuntimeException::class, 'PHEMA_EXPECTED_LARAVEL');
    expect(fn () => $expectations->serverVersion('mysql'))->toThrow(RuntimeException::class, 'PHEMA_EXPECTED_MYSQL');
    expect(fn () => $expectations->serverVersion('mariadb'))->toThrow(RuntimeException::class, 'PHEMA_EXPECTED_MARIADB');
    expect(fn () => $expectations->serverVersion('pgsql'))->toThrow(RuntimeException::class, 'PHEMA_EXPECTED_PGSQL');
    expect(fn () => $expectations->serverVersion('sqlsrv'))->toThrow(RuntimeException::class, 'PHEMA_EXPECTED_SQLSRV');
});

test('version expectations are optional locally and accept specific or generic server versions', function () {
    $local = new VersionExpectations(['CI' => false]);

    expect($local->laravelMajor())->toBeNull()
        ->and($local->serverVersion('mysql'))->toBeNull();

    $expectations = new VersionExpectations([
        'CI' => 'true',
        'PHEMA_EXPECTED_LARAVEL' => '13',
        'PHEMA_EXPECTED_SERVER_VERSION' => '8.4',
        'PHEMA_EXPECTED_MARIADB' => '11.8',
    ]);

    expect($expectations->laravelMajor())->toBe('13')
        ->and($expectations->serverVersion('mysql'))->toBe('8.4')
        ->and($expectations->serverVersion('mariadb'))->toBe('11.8')
        ->and($expectations->serverVersion('sqlite'))->toBeNull();
});
