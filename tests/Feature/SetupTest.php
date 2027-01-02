<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SetupApp;

use function Pest\Laravel\artisan;

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');
$question = 'Are you sure you want to run this command?';
$create = 'Would you like to create it?';

foreach ($plan->run as $engine) {
    test("{$engine}: phema:setup loads the schema and runs the pending migrations in the next batch", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            $app->default($database);

            expect(Artisan::call('phema:setup'))->toBe(0)
                ->and(SetupApp::schema($database)->hasTable('load_children'))->toBeTrue()
                ->and(SetupApp::schema($database)->hasTable('later'))->toBeTrue()
                ->and(SetupApp::batches($database))->toBe([
                    '2024_01_01_000001_m1' => 1,
                    '2024_01_01_000002_m2' => 2,
                    SetupApp::PENDING => 3,
                ]);
        });
    });

    test("{$engine}: phema:setup changes nothing in a database with tables unless told to ignore them, and then drops nothing", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            SetupApp::precious($database);

            $exit = Artisan::call('phema:setup', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('Phema will not load into a database')->toContain('Use --ignore-existing-tables')
                ->and(SetupApp::schema($database)->hasTable('load_parents'))->toBeFalse()
                ->and(SetupApp::schema($database)->hasTable('later'))->toBeFalse()
                ->and(SetupApp::schema($database)->hasTable('migrations'))->toBeFalse();

            expect(Artisan::call('phema:setup', ['--database' => $database->connection, '--force' => true]))->toBe(1)
                ->and(SetupApp::schema($database)->hasTable('load_parents'))->toBeFalse();

            expect(Artisan::call('phema:setup', ['--database' => $database->connection, '--ignore-existing-tables' => true]))->toBe(0)
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep')
                ->and(SetupApp::schema($database)->hasTable('load_parents'))->toBeTrue()
                ->and(SetupApp::schema($database)->hasTable('later'))->toBeTrue();
        });
    });

    test("{$engine}: phema:setup uses --database and leaves the default connection's database alone", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $default = $app->database('a');
            $other = $app->database('b');
            $app->default($default);
            SetupApp::precious($default);

            expect(Artisan::call('phema:setup', ['--database' => $other->connection]))->toBe(0)
                ->and(SetupApp::schema($other)->hasTable('later'))->toBeTrue()
                ->and(SetupApp::schema($default)->hasTable('load_parents'))->toBeFalse()
                ->and(SetupApp::schema($default)->hasTable('later'))->toBeFalse()
                ->and(SetupApp::schema($default)->hasTable('migrations'))->toBeFalse()
                ->and(DB::getDefaultConnection())->toBe($default->connection);
        });
    });

    if ($engine === 'sqlsrv') {
        test("{$engine}: phema:setup offers no missing database and prints what the server says", function (array $options) use ($engine) {
            SetupApp::run($engine, function (SetupApp $app) use ($options): void {
                $database = $app->database();
                DB::purge($database->connection);
                Engines::dropDatabase($database->engine, $database->name);

                $exit = Artisan::call('phema:setup', ['--database' => $database->connection] + $options);
                $output = Artisan::output();

                expect($exit)->toBe(1)
                    ->and($output)->toContain('Cannot open database "'.$database->name.'" requested by the login.')
                    ->and(str_contains($output, 'Would you like to create it?'))->toBeFalse()
                    ->and(fn () => SetupApp::schema($database)->getTables())->toThrow(Exception::class);
            });
        })->with(['asking' => [[]], 'forced' => [['--force' => true]]]);
    }

    // SQL Server offers no missing database, as migrate does not there.
    if ($engine !== 'sqlsrv') {
        test("{$engine}: phema:setup creates a missing database after a yes", function () use ($engine, $create) {
            SetupApp::run($engine, function (SetupApp $app) use ($create): void {
                $database = $app->database();
                DB::purge($database->connection);
                Engines::dropDatabase($database->engine, $database->name);

                SetupApp::artisan('phema:setup', $database)
                    ->expectsConfirmation($create, 'yes')
                    ->assertExitCode(0);

                expect(SetupApp::schema($database)->hasTable('load_parents'))->toBeTrue()
                    ->and(SetupApp::schema($database)->hasTable('later'))->toBeTrue();
            });
        });
    }

    // SQL Server offers no missing database, as migrate does not there.
    if ($engine !== 'sqlsrv') {
        test("{$engine}: phema:setup leaves a missing database missing after a no, or with --no-interaction", function () use ($engine, $create) {
            SetupApp::run($engine, function (SetupApp $app) use ($create): void {
                $database = $app->database();
                DB::purge($database->connection);
                Engines::dropDatabase($database->engine, $database->name);

                SetupApp::artisan('phema:setup', $database)
                    ->expectsConfirmation($create, 'no')
                    ->assertExitCode(1);

                expect(fn () => SetupApp::schema($database)->getTables())->toThrow(Exception::class);
                DB::purge($database->connection);

                expect(Artisan::call('phema:setup', ['--database' => $database->connection, '--no-interaction' => true]))->toBe(1)
                    ->and(fn () => SetupApp::schema($database)->getTables())->toThrow(Exception::class);
            });
        });
    }
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('phema:setup in production changes nothing after a no, not even a missing database', function () use ($engine, $question) {
        SetupApp::run($engine, function (SetupApp $app) use ($question): void {
            $database = $app->database();
            DB::purge($database->connection);
            Engines::dropDatabase($database->engine, $database->name);
            SetupApp::production();

            SetupApp::artisan('phema:setup', $database)
                ->expectsConfirmation($question, 'no')
                ->assertExitCode(1);

            expect(is_file(Engines::sqliteDatabasePath($database->name)))->toBeFalse();
        });
    });

    test('phema:setup in production asks before loading, refuses --no-interaction and takes --force', function () use ($engine, $question) {
        SetupApp::run($engine, function (SetupApp $app) use ($question): void {
            $database = $app->database();
            SetupApp::production();

            expect(Artisan::call('phema:setup', ['--database' => $database->connection, '--no-interaction' => true]))->toBe(1)
                ->and(SetupApp::schema($database)->getTables())->toBe([]);

            SetupApp::artisan('phema:setup', $database)
                ->expectsConfirmation($question, 'yes')
                ->assertExitCode(0);
            expect(SetupApp::schema($database)->hasTable('later'))->toBeTrue();

            $second = $app->database('b');
            expect(Artisan::call('phema:setup', ['--database' => $second->connection, '--force' => true]))->toBe(0)
                ->and(SetupApp::schema($second)->hasTable('later'))->toBeTrue();
        });
    });

    test('phema:setup checks the schema file before it touches the database', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            DB::purge($database->connection);
            Engines::dropDatabase($database->engine, $database->name);
            config(['phema.schema_file' => $app->file('broken.php', '<?php return 1;')]);

            $exit = Artisan::call('phema:setup', ['--database' => $database->connection, '--force' => true]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('must return an instance of')
                ->and(is_file(Engines::sqliteDatabasePath($database->name)))->toBeFalse();
        });
    });

    test('without --database phema:setup uses the current default connection', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $first = $app->database('a');
            $second = $app->database('b');

            // Laravel 12's migrator keeps the default it saw here.
            $app->default($first);
            app(Migrator::class)->usingConnection($second->connection, fn (): bool => true);
            $app->default($second);

            expect(Artisan::call('phema:setup'))->toBe(0)
                ->and(SetupApp::schema($second)->hasTable('later'))->toBeTrue()
                ->and(SetupApp::schema($first)->getTables())->toBe([]);
        });
    });
}

foreach ($plan->run as $engine) {
    test("{$engine}: phema:setup runs no migrations after a failed load", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            SetupApp::precious($database, 'load_children');

            $exit = Artisan::call('phema:setup', ['--database' => $database->connection, '--ignore-existing-tables' => true]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('Phema could not load table [load_children]')
                ->and(SetupApp::schema($database)->hasTable('later'))->toBeFalse()
                ->and(SetupApp::schema($database)->hasTable('migrations'))->toBeFalse();
        });
    });

    test("{$engine}: phema:setup never loads Laravel's own schema dump", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            // With no migration recorded, migrate would otherwise load this.
            $app->file("schema/{$database->connection}-schema.sql", 'create table from_dump (id integer);');
            config(['phema.schema_file' => $app->file('no_migrations.php', <<<'PHP'
                <?php

                return new class extends Phema\PhemaSchema
                {
                    public function definition(): void
                    {
                        Illuminate\Support\Facades\Schema::create('only_table', function ($table) {
                            $table->increments('id');
                        });
                    }

                    public function migrations(): array
                    {
                        return [];
                    }
                };
                PHP)]);

            $exit = Artisan::call('phema:setup', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(0)
                ->and($output)->not->toContain('Loading stored database schemas')
                ->and(SetupApp::schema($database)->hasTable('from_dump'))->toBeFalse()
                ->and(SetupApp::schema($database)->hasTable('only_table'))->toBeTrue()
                ->and(SetupApp::batches($database))->toBe([SetupApp::PENDING => 1]);
        });
    });
}

foreach ($plan->run as $engine) {
    test("{$engine}: --force and --ignore-existing-tables each answer only their own question in production", function () use ($engine, $question) {
        SetupApp::run($engine, function (SetupApp $app) use ($question): void {
            $database = $app->database();
            SetupApp::precious($database);
            SetupApp::production();
            $setup = fn (array $options): int => Artisan::call('phema:setup', [
                '--database' => $database->connection,
                '--no-interaction' => true,
                ...$options,
            ]);
            $unchanged = fn (): bool => ! SetupApp::schema($database)->hasTable('load_parents')
                && ! SetupApp::schema($database)->hasTable('migrations');

            expect($setup(['--force' => true]))->toBe(1)
                ->and(Artisan::output())->toContain('Use --ignore-existing-tables')
                ->and($unchanged())->toBeTrue()
                ->and($setup(['--ignore-existing-tables' => true]))->toBe(1)
                ->and($unchanged())->toBeTrue();

            $pending = artisan('phema:setup', ['--database' => $database->connection, '--ignore-existing-tables' => true]);
            assert($pending instanceof PendingCommand);
            $pending
                ->expectsConfirmation($question, 'no')
                ->assertExitCode(1);
            expect($unchanged())->toBeTrue();

            expect($setup(['--force' => true, '--ignore-existing-tables' => true]))->toBe(0)
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep')
                ->and(SetupApp::schema($database)->hasTable('later'))->toBeTrue();
        });
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('--ignore-existing-tables does not create a missing database without asking', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            DB::purge($database->connection);
            Engines::dropDatabase($database->engine, $database->name);

            $exit = Artisan::call('phema:setup', [
                '--database' => $database->connection,
                '--ignore-existing-tables' => true,
                '--no-interaction' => true,
            ]);

            expect($exit)->toBe(1)->and(is_file(Engines::sqliteDatabasePath($database->name)))->toBeFalse();
        });
    });
}

foreach ($plan->skip as $engine => $reason) {
    test("{$engine}: phema:setup")->skip($reason);
}
