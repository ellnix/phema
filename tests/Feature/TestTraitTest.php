<?php

declare(strict_types=1);

use Illuminate\Console\OutputStyle;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\ParallelRunner;
use Phema\Testing\PrepareTestDatabase;
use Phema\Tests\Support\CarelessLaravel;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SetupApp;
use Phema\Tests\Support\TestDatabase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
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

/** What migrate leaves behind, under the configured name. */
function migrationsTable(TestDatabase $database): void
{
    Artisan::call('migrate:install', ['--database' => $database->connection]);
}

foreach (Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql')->run as $engine) {
    test("{$engine}: a test run keeps tables that no migrations table vouches for", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            SetupApp::precious($database);

            [$exit, $output, $prepared] = preparedRun($app, $database, 'ClassCase');

            expect($exit)->not->toBe(0)
                ->and($output)->toContain('has tables [')->toContain('no migrations table')->toContain($database->name)
                ->toContain('phema:setup:fresh --database=prepared')
                ->and($prepared)->toBe([])
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');
        });
    });

    // Some MySQL and MariaDB servers, lower_case_table_names, give the names back in small letters.
    test("{$engine}: the migrations table is the configured one, with its prefix, on the named connection", function (string $prefix, string $table) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($prefix, $table): void {
            $database = $app->database('a', ['prefix' => $prefix]);
            $default = $app->database('b');
            $app->default($default);
            config(['database.migrations' => ['table' => $table]]);
            SetupApp::precious($database);
            // Neither the default connection's, nor one by another name, counts.
            migrationsTable($default);
            SetupApp::precious($database, 'migrations');
            $prepare = fn () => app(PrepareTestDatabase::class)->from(['--database' => $database->connection]);

            expect($prepare)->toThrow(RuntimeException::class, "[{$database->connection}] connection has tables")
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');

            migrationsTable($database);
            $prepare();

            expect(SetupApp::schema($database)->hasTable('precious'))->toBeFalse()
                ->and(SetupApp::schema($database)->hasTable('later'))->toBeTrue();
        });
    })->with(['small letters' => ['app_', 'applied'], 'capitals' => ['App_', 'Applied']]);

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
            migrationsTable($database);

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
            migrationsTable($database);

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
            migrationsTable($database);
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
            migrationsTable($database);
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

foreach (Engines::only('sqlite')->run as $engine) {
    test('views of a SQLite file count, and its own tables do not', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            $connection = DB::connection($database->connection);
            $prepare = fn () => app(PrepareTestDatabase::class)->from(['--database' => $database->connection]);
            $connection->statement('create view one as select 1 as one');

            expect($prepare)->toThrow(RuntimeException::class, 'has views [main.one]');

            $connection->statement('drop view one');
            // Leaves sqlite_sequence behind.
            $connection->statement('create table gone (id integer primary key autoincrement)');
            $connection->statement('drop table gone');
            $prepare();

            expect(SetupApp::schema($database)->hasTable('later'))->toBeTrue();
        });
    });

    test('a migrations table that only a read server has does not let the preparation drop anything', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database('a');
            $replica = $app->database('b');
            SetupApp::precious($database);
            migrationsTable($replica);
            $connection = "database.connections.{$database->connection}";
            config([
                "{$connection}.read" => ['database' => config("database.connections.{$replica->connection}.database")],
                "{$connection}.write" => ['database' => config("{$connection}.database")],
            ]);
            DB::purge($database->connection);

            expect(fn () => app(PrepareTestDatabase::class)->from(['--database' => $database->connection]))
                ->toThrow(RuntimeException::class, 'has tables [main.precious]');
        });
    });

    test('a LazilyRefreshDatabase preparation that failed in a request is tried again', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            [$exit, $output] = preparedRun($app, $app->database(), 'LazyFailCase', $app->file('broken.php', '<?php return 1;'));

            expect($output)->toContain('OK (1 test')
                ->and($exit)->toBe(0);
        });
    });
}

foreach (Engines::only('mysql', 'mariadb')->run as $engine) {
    test("{$engine}: views count where they would be dropped", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            DB::connection($database->connection)->statement('create view one as select 1 as one');
            $prepare = fn (bool $views) => app(PrepareTestDatabase::class)->from(['--database' => $database->connection, '--drop-views' => $views]);

            expect(fn () => $prepare(true))->toThrow(RuntimeException::class, 'has views [');

            $prepare(false);

            expect(SetupApp::schema($database)->hasView('one'))->toBeTrue();
        });
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('tables that db:wipe keeps do not count', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database('a', ['dont_drop' => ['kept']]);
            SetupApp::precious($database, 'kept');

            app(PrepareTestDatabase::class)->from(['--database' => $database->connection]);

            expect(SetupApp::table($database, 'kept')->value('value'))->toBe('keep')
                ->and(SetupApp::schema($database)->hasTable('later'))->toBeTrue();
        });
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('a console output registered as an instance is back after the preparation', function (bool $bound) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($bound): void {
            $database = $app->database();

            if ($bound) {
                app()->bind(OutputStyle::class, fn () => throw new LogicException('the binding'));
            }

            $mine = new OutputStyle(new ArrayInput([]), new BufferedOutput);
            app()->instance(OutputStyle::class, $mine);

            app(PrepareTestDatabase::class)->from(['--database' => $database->connection]);

            expect(app(OutputStyle::class))->toBe($mine);
        });
    })->with(['alone' => false, 'over a binding' => true]);

    test('a console output singleton keeps the instance it has made', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            app()->singleton(OutputStyle::class, fn () => new OutputStyle(new ArrayInput([]), new BufferedOutput));
            $made = app(OutputStyle::class);

            app(PrepareTestDatabase::class)->from(['--database' => $database->connection]);

            expect(app(OutputStyle::class))->toBe($made);
        });
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('views of a SQLite database in memory count, as the wipe ends the database', function () use ($engine) {
        SetupApp::run($engine, function (): void {
            config(['database.connections.memory_case' => Engines::connectionConfig('sqlite', ':memory:')]);
            DB::connection('memory_case')->statement('create view one as select 1 as one');

            expect(fn () => app(PrepareTestDatabase::class)->from(['--database' => 'memory_case']))
                ->toThrow(RuntimeException::class, 'has views [main.one]')
                ->and(Schema::connection('memory_case')->hasView('one'))->toBeTrue();
        });
    });

    test('the preparation leaves the connection reading from where it read before', function (bool $onWrite, ?string $failure) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($onWrite, $failure): void {
            $database = $app->database('a');
            $replica = $app->database('b');
            migrationsTable($database);
            SetupApp::precious($replica, 'where');
            $connection = "database.connections.{$database->connection}";
            config([
                "{$connection}.read" => ['database' => config("database.connections.{$replica->connection}.database")],
                "{$connection}.write" => ['database' => config("{$connection}.database")],
                "{$connection}.sticky" => true,
            ]);
            DB::purge($database->connection);
            DB::connection($database->connection)->useWriteConnectionWhenReading($onWrite);
            // With "sticky", this alone sends the reads that follow to the write server.
            DB::connection($database->connection)->statement('delete from migrations');

            if ($failure !== null) {
                config(['phema.schema_file' => $app->file('failing.php', $failure)]);
            }

            try {
                app(PrepareTestDatabase::class)->from(['--database' => $database->connection]);
                $failed = false;
            } catch (RuntimeException) {
                $failed = true;
            }

            // What changed records do with "sticky" is not for the preparation to say.
            DB::connection($database->connection)->forgetRecordModificationState();

            expect($failed)->toBe($failure !== null)
                // Only the read server has this table.
                ->and(DB::connection($database->connection)->select("select name from sqlite_master where name = 'where'"))->toHaveCount($onWrite ? 0 : 1);
        });
    })->with(['on the read server' => false, 'on the write server' => true])->with([
        'succeeding' => [null],
        'failing in the load' => ['<?php return new class extends Phema\PhemaSchema { public function definition(): void { throw new LogicException("no"); } public function migrations(): array { return []; } };'],
    ]);

    afterEach(function (): void {
        (new ReflectionProperty(Connection::class, 'resolvers'))->setValue(null, []);
    });

    test('a database that cannot be asked leaves the default connection as it was', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            $default = DB::getDefaultConnection();
            CarelessLaravel::install();
            $app->file('broken.sqlite', str_repeat('not a database ', 100));
            config(["database.connections.{$database->connection}.database" => dirname($app->file('x', '')).'/broken.sqlite']);
            DB::purge($database->connection);

            expect(fn () => app(PrepareTestDatabase::class)->from(['--database' => $database->connection]))->toThrow(RuntimeException::class)
                ->and(DB::getDefaultConnection())->toBe($default);
        });
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('views and types count where they would be dropped', function (string $create, string $option, string $listed) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($create, $option, $listed): void {
            $database = $app->database();
            $connection = DB::connection($database->connection);
            $connection->statement($create);
            $exists = fn (): bool => (bool) $connection->scalar("select to_regtype('one') is not null or to_regclass('one') is not null");
            $prepare = fn (bool $drop) => app(PrepareTestDatabase::class)->from(['--database' => $database->connection, $option => $drop]);

            expect(fn () => $prepare(true))->toThrow(RuntimeException::class, $listed)
                ->and($exists())->toBeTrue();

            $prepare(false);

            expect($exists())->toBeTrue()
                ->and(SetupApp::schema($database)->hasTable('later'))->toBeTrue();
        });
    })->with([
        'a view' => ['create view one as select 1 as one', '--drop-views', 'has views [public.one]'],
        'an enum' => ["create type one as enum ('a')", '--drop-types', 'has types [public.one]'],
        'a domain' => ['create domain one as integer', '--drop-types', 'has types [public.one]'],
        'a composite type' => ['create type one as (a integer)', '--drop-types', 'has types [public.one]'],
    ]);

    test('what an extension owns does not count', function (string $extension, string $option) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($extension, $option): void {
            $database = $app->database();
            DB::connection($database->connection)->statement("create extension {$extension}");

            try {
                app(PrepareTestDatabase::class)->from(['--database' => $database->connection, $option => true]);
                $message = '';
            } catch (RuntimeException $error) {
                // Laravel 12 then fails to drop a view of the extension, which is its own matter.
                $message = $error->getMessage();
            }

            expect(str_contains($message, 'no migrations table'))->toBeFalse();
        });
    })->with([
        'types' => ['citext', '--drop-types'],
        'views' => ['pg_buffercache', '--drop-views'],
    ]);
}

foreach (Engines::only('sqlite')->run as $engine) {
    // Without it the trait takes the setting for off.
    test('Laravel still has the property that says where a connection reads from', function () use ($engine) {
        expect(property_exists(Connection::class, 'readOnWriteConnection'))->toBeTrue($engine);
    });

    test('a connection that cannot be used fails the preparation in Phema\'s words', function (Closure $arrange) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($arrange): void {
            $name = $arrange($app);

            expect(fn () => app(PrepareTestDatabase::class)->from(['--database' => $name]))
                ->toThrow(RuntimeException::class, 'Phema could not prepare the test database');
        });
    })->with([
        'an unknown name' => [fn (SetupApp $app): string => 'nowhere'],
        'a missing SQLite file that is read from where it is written' => [function (SetupApp $app): string {
            $database = $app->database();
            config(["database.connections.{$database->connection}.database" => '/nowhere/database.sqlite']);
            DB::purge($database->connection);
            DB::connection($database->connection)->useWriteConnectionWhenReading();

            return $database->connection;
        }],
    ]);
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('a transaction the caller has open does not leave the reads on the write server', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database('a');
            $replica = $app->database('b');
            $connection = "database.connections.{$database->connection}";
            config([
                "{$connection}.read" => ['database' => $replica->name],
                "{$connection}.write" => ['database' => $database->name],
            ]);
            DB::purge($database->connection);
            DB::connection($database->connection)->beginTransaction();

            app(PrepareTestDatabase::class)->from(['--database' => $database->connection]);

            while (DB::connection($database->connection)->transactionLevel() > 0) {
                DB::connection($database->connection)->rollBack();
            }

            expect(DB::connection($database->connection)->scalar('select current_database()'))->toBe($replica->name);
        });
    });
}
