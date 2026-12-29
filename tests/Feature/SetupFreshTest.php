<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SetupApp;

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql');
$question = 'Are you sure you want to run this command?';

foreach ($plan->run as $engine) {
    test("{$engine}: phema:setup:fresh wipes without a migrations table, twice in a row, and no neighbouring database", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database('a', ['prefix' => 'app_']);
            $neighbour = $app->database('b');
            SetupApp::precious($neighbour);
            SetupApp::precious($database);
            DB::connection($database->connection)->statement('create table unprefixed (id integer)');
            $app->default($database);

            foreach ([1, 2] as $run) {
                expect(Artisan::call('phema:setup:fresh'))->toBe(0)
                    ->and(SetupApp::schema($database)->hasTable('precious'))->toBeFalse()
                    ->and(collect(SetupApp::schema($database)->getTables())->pluck('name'))->not->toContain('unprefixed')
                    ->and(SetupApp::schema($database)->hasTable('load_children'))->toBeTrue()
                    ->and(SetupApp::batches($database))->toBe([
                        '2024_01_01_000001_m1' => 1,
                        '2024_01_01_000002_m2' => 2,
                        SetupApp::PENDING => 3,
                    ]);
            }

            expect(SetupApp::table($neighbour, 'precious')->value('value'))->toBe('keep');
        });
    });

    test("{$engine}: phema:setup:fresh wipes the connection named by --database, not the default", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $default = $app->database('a');
            $other = $app->database('b');
            SetupApp::precious($default);
            SetupApp::precious($other);
            $app->default($default);

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $other->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(0)
                ->and($output)->toContain("[{$other->connection}]")->toContain($other->name)->toContain('every')
                ->and(SetupApp::schema($other)->hasTable('precious'))->toBeFalse()
                ->and(SetupApp::schema($other)->hasTable('later'))->toBeTrue()
                ->and(SetupApp::table($default, 'precious')->value('value'))->toBe('keep')
                ->and(SetupApp::schema($default)->hasTable('load_parents'))->toBeFalse();
        });
    });

    test("{$engine}: phema:setup:fresh creates a missing database after a yes", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            DB::purge($database->connection);
            Engines::dropDatabase($database->engine, $database->name);

            SetupApp::artisan('phema:setup:fresh', $database)
                ->expectsConfirmation('Would you like to create it?', 'yes')
                ->assertExitCode(0);

            expect(SetupApp::schema($database)->hasTable('later'))->toBeTrue();
        });
    });

    test("{$engine}: phema:setup:fresh drops views only with --drop-views", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($engine): void {
            $database = $app->database();
            DB::connection($database->connection)->statement('create view lone_view as select 1 as value');
            $views = fn (): array => array_column(SetupApp::schema($database)->getViews($engine === 'pgsql' ? 'public' : ($engine === 'sqlite' ? 'main' : $database->name)), 'name');

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(0);

            // Laravel empties a SQLite database file, views included, and the output says so.
            if ($engine === 'sqlite') {
                expect($views())->toBe([])->and($output)->toContain('views and triggers');

                return;
            }

            expect($views())->toBe(['lone_view'])->and($output)->not->toContain('every view');

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection, '--drop-views' => true]);
            $output = Artisan::output();

            expect($exit)->toBe(0)
                ->and($output)->toContain('every view')
                ->and($views())->toBe([]);
        });
    });

    test("{$engine}: phema:setup:fresh runs no migrations after a failed load", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            config(['phema.schema_file' => $app->file('failing.php', <<<'PHP'
                <?php

                return new class extends Phema\PhemaSchema
                {
                    public function definition(): void
                    {
                        foreach (['twice', 'twice'] as $name) {
                            Illuminate\Support\Facades\Schema::create($name, function ($table) {
                                $table->increments('id');
                            });
                        }
                    }

                    public function migrations(): array
                    {
                        return ['2024_01_01_000000_twice'];
                    }
                };
                PHP)]);

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('Phema could not load table [twice]')
                ->and(SetupApp::schema($database)->hasTable('later'))->toBeFalse()
                ->and(SetupApp::schema($database)->hasTable('migrations'))->toBeFalse();
        });
    });

    test("{$engine}: phema:setup:fresh respects prohibited destructive commands", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            SetupApp::precious($database);

            try {
                DB::prohibitDestructiveCommands();

                $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection, '--force' => true]);
                $output = Artisan::output();
            } finally {
                DB::prohibitDestructiveCommands(false);
            }

            expect($exit)->toBe(1)
                ->and($output)->toContain('prohibited')
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep')
                ->and(SetupApp::schema($database)->hasTable('load_parents'))->toBeFalse()
                ->and(SetupApp::schema($database)->hasTable('later'))->toBeFalse();
        });
    });

    test("{$engine}: phema:setup:fresh in production drops nothing without a yes", function () use ($engine, $question) {
        SetupApp::run($engine, function (SetupApp $app) use ($question): void {
            $database = $app->database();
            SetupApp::precious($database);
            SetupApp::production();

            SetupApp::artisan('phema:setup:fresh', $database)
                ->expectsOutputToContain($database->name)
                ->expectsConfirmation($question, 'no')
                ->assertExitCode(1);

            expect(Artisan::call('phema:setup:fresh', ['--database' => $database->connection, '--no-interaction' => true]))->toBe(1)
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep')
                ->and(SetupApp::schema($database)->hasTable('load_parents'))->toBeFalse();

            SetupApp::artisan('phema:setup:fresh', $database)
                ->expectsConfirmation($question, 'yes')
                ->assertExitCode(0);

            expect(SetupApp::schema($database)->hasTable('precious'))->toBeFalse()
                ->and(Artisan::call('phema:setup:fresh', ['--database' => $database->connection, '--force' => true]))->toBe(0);
        });
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('an unusable schema file drops nothing', function (?string $contents, string $message) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($contents, $message): void {
            $database = $app->database();
            SetupApp::precious($database);
            config(['phema.schema_file' => $contents === null ? '/nowhere/schema.php' : $app->file('bad.php', $contents)]);

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection, '--force' => true]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain($message)
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');
        });
    })->with([
        'missing' => [null, 'is missing or is not a file'],
        'a syntax error' => ['<?php return new class {', 'is not valid PHP'],
        'another return value' => ['<?php return new stdClass;', 'must return an instance of'],
    ]);

    test('without --database phema:setup:fresh wipes the current default connection', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $first = $app->database('a');
            $second = $app->database('b');
            SetupApp::precious($first);
            SetupApp::precious($second);

            // Laravel 12's migrator keeps the default it saw here.
            $app->default($first);
            app(Migrator::class)->usingConnection($second->connection, fn (): bool => true);
            $app->default($second);

            expect(Artisan::call('phema:setup:fresh'))->toBe(0)
                ->and(SetupApp::schema($second)->hasTable('precious'))->toBeFalse()
                ->and(SetupApp::schema($second)->hasTable('later'))->toBeTrue()
                ->and(SetupApp::table($first, 'precious')->value('value'))->toBe('keep');
        });
    });
}

foreach (Engines::only('sqlite', 'mysql', 'mariadb')->run as $engine) {
    test("{$engine}: phema:setup:fresh refuses --drop-types before dropping anything", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            SetupApp::precious($database);

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection, '--drop-types' => true]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('Only PostgreSQL supports --drop-types')
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');
        });
    });
}

foreach (Engines::only('mysql', 'mariadb')->run as $engine) {
    test("{$engine}: phema:setup:fresh drops nothing under a SQL mode that the load refuses", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database('a', ['modes' => ['NO_BACKSLASH_ESCAPES']]);
            SetupApp::precious($database);

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('NO_BACKSLASH_ESCAPES')
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');
        });
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('phema:setup:fresh wipes every schema of the search_path, drops types on request and keeps the rest', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database('a', ['search_path' => 'public,app', 'dont_drop' => ['spatial_ref_sys', 'kept']]);
            $connection = DB::connection($database->connection);
            $connection->statement('create schema app');
            $connection->statement('create schema outside');
            $connection->statement('create table app.in_path (id integer)');
            $connection->statement('create table outside.not_in_path (id integer)');
            $connection->statement("create type mood as enum ('happy')");
            SetupApp::precious($database, 'kept');
            $types = fn (): array => array_column(SetupApp::schema($database)->getTypes('public'), 'name');

            expect(Artisan::call('phema:setup:fresh', ['--database' => $database->connection]))->toBe(0)
                ->and($types())->toContain('mood')
                ->and(SetupApp::table($database, 'kept')->value('value'))->toBe('keep')
                ->and(SetupApp::schema($database)->hasTable('app.in_path'))->toBeFalse()
                ->and(SetupApp::schema($database)->hasTable('outside.not_in_path'))->toBeTrue();

            $connection->statement('drop table load_children, load_parents, later, migrations');
            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection, '--drop-types' => true]);
            $output = Artisan::output();

            expect($exit)->toBe(0)
                ->and($output)->toContain('search_path [public, app]')->toContain('every type and domain')
                ->and($types())->not->toContain('mood');
        });
    });
}

foreach ($plan->skip as $engine => $reason) {
    test("{$engine}: phema:setup:fresh")->skip($reason);
}
