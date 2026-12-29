<?php

declare(strict_types=1);

use Phema\Tests\Support\EnginePlan;
use Phema\Tests\Support\EngineSelection;

/**
 * @param  array<string, string|false>  $env
 * @param  callable(string): bool  $canConnect
 */
function planFor(array $env, callable $canConnect): EnginePlan
{
    return (new EngineSelection($env))->plan($canConnect);
}

test('a local run requires SQLite, probes the other engines and skips unreachable ones with a start command', function () {
    $probed = [];

    $plan = planFor(
        ['PHEMA_TEST_ENGINES' => false, 'CI' => false],
        function (string $engine) use (&$probed): bool {
            $probed[] = $engine;

            return $engine === 'sqlite';
        },
    );

    expect($plan->run)->toBe(['sqlite'])
        ->and($plan->skip)->toHaveKeys(['mysql', 'mariadb', 'pgsql'])
        ->and($probed)->toBe(['sqlite', 'mysql', 'mariadb', 'pgsql'])
        ->and($plan->skip['mysql'])->toContain('docker compose up -d --wait mysql')
        ->and($plan->skip['mariadb'])->toContain('docker compose up -d --wait mariadb')
        ->and($plan->skip['pgsql'])->toContain('docker compose up -d --wait postgres');
});

test('a local run without the variable runs reachable engines and skips only unreachable ones', function () {
    $probed = [];

    $plan = planFor(
        ['PHEMA_TEST_ENGINES' => false, 'CI' => false],
        function (string $engine) use (&$probed): bool {
            $probed[] = $engine;

            return in_array($engine, ['sqlite', 'mysql', 'pgsql'], true);
        },
    );

    expect($plan->run)->toBe(['sqlite', 'mysql', 'pgsql'])
        ->and($plan->skip)->toHaveKeys(['mariadb'])
        ->and($probed)->toBe(['sqlite', 'mysql', 'mariadb', 'pgsql'])
        ->and($plan->skip['mariadb'])->toContain('docker compose up -d --wait mariadb');
});

test('a local run fails when SQLite is missing', function () {
    expect(fn () => planFor(
        ['PHEMA_TEST_ENGINES' => false, 'CI' => false],
        fn (string $engine): bool => false,
    ))->toThrow(RuntimeException::class, 'SQLite is required');
});

test('a listed engine runs and unlisted engines do not run', function () {
    $probed = [];

    $plan = planFor(
        ['PHEMA_TEST_ENGINES' => 'mysql', 'CI' => false],
        function (string $engine) use (&$probed): bool {
            $probed[] = $engine;

            return $engine === 'mysql';
        },
    );

    expect($plan->run)->toBe(['mysql'])
        ->and($plan->skip)->toBe([])
        ->and($probed)->toBe(['mysql']);
});

test('a local run fails when a listed engine is unreachable', function () {
    expect(fn () => planFor(
        ['PHEMA_TEST_ENGINES' => 'pgsql', 'CI' => false],
        fn (string $engine): bool => false,
    ))->toThrow(RuntimeException::class, 'requires the pgsql engine');
});

test('the variable accepts a trimmed comma-separated list without duplicates', function () {
    $plan = planFor(
        ['PHEMA_TEST_ENGINES' => ' mysql , pgsql , mysql ', 'CI' => false],
        fn (string $engine): bool => in_array($engine, ['mysql', 'pgsql'], true),
    );

    expect($plan->run)->toBe(['mysql', 'pgsql'])
        ->and($plan->skip)->toBe([]);
});

test('an unknown or empty engine list fails', function (string $value) {
    expect(fn () => planFor(
        ['PHEMA_TEST_ENGINES' => $value, 'CI' => false],
        fn (string $engine): bool => true,
    ))->toThrow(RuntimeException::class);
})->with([
    'unknown engine' => 'oracle',
    'empty list' => '',
    'only commas' => ' , ',
]);

test('CI fails when the variable is not set', function () {
    expect(fn () => planFor(
        ['PHEMA_TEST_ENGINES' => false, 'CI' => 'true'],
        fn (string $engine): bool => true,
    ))->toThrow(RuntimeException::class, 'PHEMA_TEST_ENGINES must be set');
});

test('CI runs only the listed engines and never skips', function () {
    $probed = [];

    $plan = planFor(
        ['PHEMA_TEST_ENGINES' => 'sqlite,mariadb', 'CI' => 'true'],
        function (string $engine) use (&$probed): bool {
            $probed[] = $engine;

            return in_array($engine, ['sqlite', 'mariadb'], true);
        },
    );

    expect($plan->run)->toBe(['sqlite', 'mariadb'])
        ->and($plan->skip)->toBe([])
        ->and($probed)->toBe(['sqlite', 'mariadb']);
});

test('CI fails when a listed engine is unreachable', function () {
    expect(fn () => planFor(
        ['PHEMA_TEST_ENGINES' => 'mysql', 'CI' => 'true'],
        fn (string $engine): bool => false,
    ))->toThrow(RuntimeException::class, 'requires the mysql engine');
});
