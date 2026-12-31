<?php

declare(strict_types=1);

use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\ParallelRunner;
use Phema\Testing\PrepareTestDatabase;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SetupApp;
use Phema\Tests\Support\TestDatabase;
use Symfony\Component\Process\Process;

/**
 * Runs one of the fixture test cases in a test run of its own.
 *
 * @return array{int, string, list<string>} The exit code, the output and the database of each preparation.
 */
function preparedRun(SetupApp $app, TestDatabase $database, string $case, ?string $schema = null, int $processes = 0, ?string $guard = null): array
{
    $root = dirname(__DIR__, 2);
    $log = $app->file('prepared.log', '');
    unlink($log);
    $config = $app->file('phpunit.xml', <<<XML
        <phpunit bootstrap="{$root}/vendor/autoload.php">
            <testsuites><testsuite name="prepared"><file>{$root}/tests/Fixtures/TestTrait/{$case}.php</file></testsuite></testsuites>
            <php><env name="APP_ENV" value="testing" force="true"/></php>
        </phpunit>
        XML);

    $command = $processes === 0
        ? ["{$root}/vendor/bin/phpunit", '--configuration', $config]
        // Laravel's runner starts the application in the parent process too.
        : ['-d', "auto_prepend_file={$root}/tests/Fixtures/TestTrait/bootstrap.php", "{$root}/vendor/bin/paratest", '--configuration', $config, '--processes', (string) $processes, '--functional', '--runner', ParallelRunner::class];

    $process = new Process([PHP_BINARY, ...$command], $root, [
        'PHEMA_TRAIT_ENGINE' => $database->engine,
        'PHEMA_TRAIT_DATABASE' => $database->engine === 'sqlite' ? Engines::sqliteDatabasePath($database->name) : $database->name,
        'PHEMA_TRAIT_SCHEMA' => $schema ?? __DIR__.'/../Fixtures/load_schema.php',
        'PHEMA_TRAIT_PATH' => dirname($log),
        'PHEMA_TRAIT_LOG' => $log,
        'LARAVEL_PARALLEL_TESTING' => $processes === 0 ? false : '1',
        'TEST_TOKEN' => false,
        'PHEMA_TRAIT_GUARD' => $guard ?? false,
    ], timeout: 120);
    $exit = $process->run();

    return [$exit, $process->getOutput().$process->getErrorOutput(), is_file($log) ? (file($log, FILE_IGNORE_NEW_LINES) ?: []) : []];
}

foreach (Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql')->run as $engine) {
    test("{$engine}: a test run prepares the database once and keeps each test in a transaction", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();

            [$exit, $output, $prepared] = preparedRun($app, $database, 'ClassCase');

            expect($output)->toContain('OK (2 tests')
                ->and($exit)->toBe(0)
                ->and($prepared)->toHaveCount(1)
                ->and(SetupApp::table($database, 'load_parents')->count())->toBe(0);
        });
    });

    test("{$engine}: a failed preparation is tried again by the next test, which fails too", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            SetupApp::precious($database);

            [$exit, $output] = preparedRun($app, $database, 'ClassCase', $app->file('broken.php', '<?php return new class {'));

            expect($exit)->not->toBe(0)
                ->and(substr_count($output, 'Phema could not prepare the test database'))->toBe(2)
                ->and($output)->toContain('is not valid PHP')
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');
        });
    });

    test("{$engine}: each process of a parallel run prepares a database of its own", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($engine): void {
            $database = $app->database();
            SetupApp::precious($database);
            $names = array_map(fn (int $token): string => "{$database->name}_test_{$token}", [1, 2]);

            try {
                [$exit, $output, $prepared] = preparedRun($app, $database, 'ClassCase', processes: 2);

                expect($output)->toContain('OK (2 tests')
                    ->and($exit)->toBe(0)
                    ->and($prepared)->not->toBeEmpty()
                    ->and(array_unique($prepared))->toHaveCount(count($prepared))
                    ->and(array_diff(array_map(basename(...), $prepared), $names))->toBe([])
                    ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');
            } finally {
                foreach ($names as $name) {
                    Engines::dropDatabase($engine, $name);
                }
            }
        });
    });

    test("{$engine}: LazilyRefreshDatabase prepares at the first query", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            [$exit, $output, $prepared] = preparedRun($app, $app->database(), 'LazyCase');

            expect($output)->toContain('OK (1 test')
                ->and($exit)->toBe(0)
                ->and($prepared)->toHaveCount(1);
        });
    });

    test("{$engine}: the seeder runs once, outside the transactions", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();

            [$exit, $output] = preparedRun($app, $database, 'SeedCase');

            expect($output)->toContain('OK (2 tests')
                ->and($exit)->toBe(0)
                ->and(SetupApp::table($database, 'load_parents')->pluck('id')->all())->toBe([7]);
        });
    });

    test("{$engine}: preparing a test database never writes the schema file", function (string $case) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($case): void {
            $fixture = (string) file_get_contents(__DIR__.'/../Fixtures/load_schema.php');
            $schema = $app->file('copy.php', $fixture);

            [$exit, $output] = preparedRun($app, $app->database(), $case, $schema);

            expect($output)->toContain('OK (1 test')
                ->and($exit)->toBe(0)
                ->and(file_get_contents($schema))->toBe($fixture);
        });
    })->with(['DumpCase', 'LazyDumpCase', 'QueryDumpCase']);

    test("{$engine}: the trait drops nothing where phema:setup:fresh would ask or refuse", function (string $guard, string $message) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($guard, $message): void {
            $database = $app->database();
            SetupApp::precious($database);

            [$exit, $output] = preparedRun($app, $database, 'ClassCase', guard: $guard);

            expect($exit)->not->toBe(0)
                ->and($output)->toContain($message)
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');
        });
    })->with([
        'production' => ['production', 'Command cancelled'],
        'prohibited' => ['prohibited', 'prohibited from running'],
    ]);

    test("{$engine}: a missing database fails the preparation, unasked", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            DB::purge($database->connection);
            Engines::dropDatabase($database->engine, $database->name);

            [$exit, $output] = preparedRun($app, $database, 'ClassCase');

            expect($exit)->not->toBe(0)
                ->and($output)->toContain('Phema could not prepare the test database');
        });
    });

    test("{$engine}: the preparation takes the options of migrate:fresh that phema:setup:fresh has", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            SetupApp::precious($database);
            $prepare = fn (array $options) => app(PrepareTestDatabase::class)->from(['--database' => $database->connection] + $options);

            expect(fn () => $prepare(['--step' => true]))->toThrow(InvalidArgumentException::class, '[--step]')
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');

            $prepare(['--step' => false, '--path' => null, '--drop-views' => false, '--drop-types' => false, '--seed' => false]);

            expect(SetupApp::schema($database)->hasTable('precious'))->toBeFalse()
                ->and(SetupApp::schema($database)->hasTable('later'))->toBeTrue();
        });
    });

    test("{$engine}: a preparation that fails says why, drops nothing and leaves dumps as they were", function (Closure $break, array $options, string $message) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($engine, $break, $options, $message): void {
            if (isset($options['--drop-types']) && $engine === 'pgsql') {
                expect(true)->toBeTrue();

                return;
            }

            $database = $app->database();
            SetupApp::precious($database);
            $break($app);

            expect(fn () => app(PrepareTestDatabase::class)->from(['--database' => $database->connection] + $options))
                ->toThrow(RuntimeException::class, $message)
                ->and(config('phema.dumps_enabled'))->toBeTrue()
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');
        });
    })->with([
        'a missing schema file' => [fn () => config(['phema.schema_file' => '/nowhere/schema.php']), [], 'phema:dump'],
        'a broken schema file' => [fn (SetupApp $app) => config(['phema.schema_file' => $app->file('broken.php', '<?php return 1;')]), [], 'must return an instance'],
        '--drop-types off PostgreSQL' => [fn () => null, ['--drop-types' => true], 'Only PostgreSQL supports --drop-types'],
    ]);
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('a mocked console of the test neither gets the output of the preparation nor answers it', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            config(['phema.schema_file' => $app->file('broken.php', '<?php return 1;')]);
            // What mockConsoleOutput leaves bound while a command of the test runs.
            app()->bind(OutputStyle::class, fn () => throw new LogicException('the console of the test'));

            expect(fn () => app(PrepareTestDatabase::class)->from(['--database' => $database->connection]))
                ->toThrow(RuntimeException::class, 'must return an instance')
                ->and(app()->bound(OutputStyle::class))->toBeTrue();
        });
    });
}
