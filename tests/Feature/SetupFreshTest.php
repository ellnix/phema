<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\WipeCommand;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SetupApp;
use Phema\Tests\Support\TestDatabase;

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');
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

    // SQL Server offers no missing database, as migrate does not there.
    if ($engine !== 'sqlsrv') {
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
    }

    test("{$engine}: phema:setup:fresh drops views only with --drop-views", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($engine): void {
            $database = $app->database();
            DB::connection($database->connection)->statement('create view lone_view as select 1 as value');
            $views = fn (): array => array_column(SetupApp::schema($database)->getViews(match ($engine) {
                'pgsql' => 'public',
                'sqlite' => 'main',
                'sqlsrv' => 'dbo',
                default => $database->name,
            }), 'name');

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

foreach (Engines::only('pgsql')->run as $engine) {
    test('phema:setup:fresh refuses when new tables would go to a schema that db:wipe does not empty', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database('a', ['search_path' => null]);
            SetupApp::precious($database);
            $connection = DB::connection($database->connection);
            $connection->statement('create schema app');
            $connection->statement("alter database {$database->name} set search_path = app");
            DB::purge($database->connection);

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('schema [app], which db:wipe does not empty')
                ->and(SetupApp::table($database, 'public.precious')->value('value'))->toBe('keep');
        });
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('phema:setup:fresh refuses a relative SQLite path that the working directory decides', function (bool $shadowed) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($shadowed): void {
            $database = $app->database();
            SetupApp::precious($database);
            $relative = 'phema_relative.sqlite';
            $here = (string) getcwd();
            $elsewhere = dirname($app->file('cwd/.keep', ''));
            $own = base_path($relative);
            copy(Engines::sqliteDatabasePath($database->name), $own);

            if ($shadowed) {
                copy($own, "{$elsewhere}/{$relative}");
            }

            config(["database.connections.{$database->connection}.database" => $relative]);
            DB::purge($database->connection);

            try {
                chdir($elsewhere);
                $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection]);
                $output = Artisan::output();

                expect($exit)->toBe(1)
                    ->and($output)->toContain('is relative')->toContain('Nothing was dropped')
                    ->and(is_file("{$elsewhere}/{$relative}"))->toBe($shadowed)
                    ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');

                // From the application's directory the path means one file, printed in full.
                chdir(base_path());
                DB::purge($database->connection);
                $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection]);
                $output = Artisan::output();

                expect($exit)->toBe(0)->and($output)->toContain((string) realpath($own));
            } finally {
                chdir($here);
                DB::purge($database->connection);
                @unlink($own);
            }
        });
    })->with(['another file there' => true, 'no file there' => false]);

    test('phema:setup:fresh refuses when the load would use another database than db:wipe', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $wiped = $app->database('a');
            $loaded = $app->database('b');
            SetupApp::precious($wiped);

            try {
                Migrator::resolveConnectionsUsing(fn () => DB::connection($loaded->connection));
                $exit = Artisan::call('phema:setup:fresh', ['--database' => $wiped->connection]);
                $output = Artisan::output();
            } finally {
                (new ReflectionProperty(Migrator::class, 'connectionResolverCallback'))->setValue(null, null);
            }

            expect($exit)->toBe(1)
                ->and($output)->toContain('different databases')
                ->and(SetupApp::table($wiped, 'precious')->value('value'))->toBe('keep')
                ->and(SetupApp::schema($loaded)->getTables())->toBe([]);
        });
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('phema:setup:fresh names the database that --database=::read leads to', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $configured = $app->database('a');
            $real = $app->database('b');
            SetupApp::precious($configured);
            SetupApp::precious($real);
            config([
                "database.connections.{$configured->connection}.read" => ['database' => $real->name],
                "database.connections.{$configured->connection}.write" => ['database' => $real->name],
            ]);
            DB::purge($configured->connection);

            $exit = Artisan::call('phema:setup:fresh', ['--database' => "{$configured->connection}::read"]);
            $output = Artisan::output();

            expect($exit)->toBe(0)
                ->and($output)->toContain("database [{$real->name}]")->toContain('at [127.0.0.1:')
                ->and(SetupApp::schema($real)->hasTable('precious'))->toBeFalse();
        });
    });
}

foreach (Engines::only('mysql', 'mariadb')->run as $engine) {
    test("{$engine}: phema:setup:fresh refuses an endpoint connected to another database than configured", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $configured = $app->database('a');
            $real = $app->database('b');
            SetupApp::precious($configured);
            SetupApp::precious($real);
            config([
                "database.connections.{$configured->connection}.read" => ['database' => $real->name],
                "database.connections.{$configured->connection}.write" => [],
            ]);
            DB::purge($configured->connection);

            $exit = Artisan::call('phema:setup:fresh', ['--database' => "{$configured->connection}::read"]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('Nothing was dropped')
                ->and(SetupApp::table($real, 'precious')->value('value'))->toBe('keep');
        });
    });
}

// Only Laravel 13 has direct endpoints.
if ((new ReflectionClass(Connection::class))->hasMethod('hasDirectConnection')) {
    foreach (Engines::only('pgsql')->run as $engine) {
        test('phema:setup:fresh names the database of the direct endpoint, which it wipes', function () use ($engine) {
            SetupApp::run($engine, function (SetupApp $app): void {
                $pooled = $app->database('a');
                $real = $app->database('b');
                SetupApp::precious($pooled);
                SetupApp::precious($real);
                config(["database.connections.{$pooled->connection}.direct" => ['database' => $real->name]]);
                DB::purge($pooled->connection);

                $exit = Artisan::call('phema:setup:fresh', ['--database' => $pooled->connection]);
                $output = Artisan::output();

                expect($exit)->toBe(0)
                    ->and($output)->toContain("database [{$real->name}]")
                    ->and($output)->not->toContain($pooled->name)
                    ->and(SetupApp::schema($real)->hasTable('precious'))->toBeFalse();

                config(["database.connections.{$pooled->connection}.direct" => null]);
                DB::purge($pooled->connection);
                expect(SetupApp::table($pooled, 'precious')->value('value'))->toBe('keep');
            });
        });
    }
}

foreach (Engines::only('sqlite')->run as $engine) {
    // A database as a killed process leaves it: the table is only in the WAL file.
    $killed = function (SetupApp $app, TestDatabase $database): string {
        $path = Engines::sqliteDatabasePath($database->name);
        $source = $app->file('wal/source.sqlite', '');
        $writer = new PDO("sqlite:{$source}");
        $writer->exec('pragma journal_mode = wal');
        $writer->exec('pragma wal_autocheckpoint = 0');
        $writer->exec('create table old_table (id integer)');
        DB::purge($database->connection);
        copy($source, $path);
        copy("{$source}-wal", "{$path}-wal");

        return $path;
    };

    test('phema:setup:fresh leaves no table behind in a SQLite WAL file', function () use ($engine, $killed) {
        SetupApp::run($engine, function (SetupApp $app) use ($killed): void {
            $database = $app->database();
            $killed($app, $database);

            expect(Artisan::call('phema:setup:fresh', ['--database' => $database->connection]))->toBe(0)
                ->and(SetupApp::schema($database)->hasTable('old_table'))->toBeFalse()
                ->and(SetupApp::schema($database)->hasTable('later'))->toBeTrue();
        });
    });

    test('phema:setup:fresh drops nothing while another connection has a SQLite WAL database open', function () use ($engine, $killed) {
        SetupApp::run($engine, function (SetupApp $app) use ($killed): void {
            $database = $app->database();
            $path = $killed($app, $database);
            $other = new PDO("sqlite:{$path}");
            $other->query('select * from old_table');

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(1)->and($output)->toContain('Nothing was dropped');

            $tables = $other->query('select name from sqlite_master');
            assert($tables !== false);
            expect($tables->fetchAll(PDO::FETCH_COLUMN))->toBe(['old_table']);
        });
    });

    test('phema:setup:fresh refuses a SQLite URI before dropping anything', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            SetupApp::precious($database);
            $uri = 'file:'.Engines::sqliteDatabasePath($database->name);
            config(["database.connections.{$database->connection}.database" => $uri]);
            DB::purge($database->connection);

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(1)->and($output)->toContain('Configure a plain path. Nothing was dropped');
        });
    });
}

foreach (Engines::only('mysql', 'mariadb', 'pgsql')->run as $engine) {
    test("{$engine}: phema:setup:fresh loads nothing when a table is left after the wipe", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            SetupApp::precious($database);
            // Stands for another process that creates a table while this one wipes.
            DB::listen(function (QueryExecuted $query) use ($database): void {
                if (str_starts_with($query->sql, 'drop table')) {
                    DB::connection($database->connection)->statement('create table straggler (id integer)');
                }
            });

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('straggler')->toContain('nothing was loaded')
                ->and(SetupApp::schema($database)->hasTable('load_parents'))->toBeFalse();
        });
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('phema:setup:fresh says which tables and views db:wipe leaves', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection, '--drop-views' => true]);
            $output = Artisan::output();

            expect($exit)->toBe(0)
                ->and($output)->toContain('not [spatial_ref_sys]')
                ->and($output)->toContain('every view there, but no materialized view');
        });
    });
}

foreach ($plan->run as $engine) {
    test("{$engine}: phema:setup:fresh says after a failure what the wipe cost, also with --quiet", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($engine): void {
            $database = $app->database('a', ['prefix' => 'app_']);
            SetupApp::precious($database);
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
                        return [];
                    }
                };
                PHP)]);

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection, '--quiet' => true]);
            $output = Artisan::output();

            // SQL Server undoes the wipe with the load.
            if ($engine === 'sqlsrv') {
                expect($exit)->toBe(1)
                    ->and($output)->toContain('Phema could not load table')->toContain('Nothing was dropped.')->toContain('This will drop')
                    ->and(str_contains($output, 'use it to start over'))->toBeFalse()
                    ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');

                return;
            }

            expect($exit)->toBe(1)
                ->and($output)->toContain('Phema could not load table')
                ->toContain('the old tables were dropped')
                ->toContain('Restore from a backup')
                ->toContain($database->engine === 'mysql' || $database->engine === 'mariadb' ? 'It has 1 table now [' : 'It has no tables now')
                // The scope is shown however quiet the command is.
                ->toContain('This will drop')
                ->toContain('Tables Phema did not create are included, and those without the [app_] prefix.')
                ->and(str_contains($output, 'Dropped all tables'))->toBeFalse()
                // The load's own advice would be to run this very command.
                ->and(str_contains($output, 'use it to start over'))->toBeFalse();
        });
    });

    test("{$engine}: phema:setup:fresh ends with what the wipe cost when a migration throws", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            SetupApp::precious($database);
            $app->file('migrations/2024_03_01_000000_broken.php', <<<'PHP'
                <?php

                return new class extends Illuminate\Database\Migrations\Migration
                {
                    public function up(): void
                    {
                        throw new RuntimeException('Broken migration.');
                    }
                };
                PHP);

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection, '--quiet' => true]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('Broken migration.')->toContain('the old tables were dropped')
                ->and((int) strpos($output, 'the old tables were dropped'))->toBeGreaterThan((int) strpos($output, 'Broken migration.'));
        });
    });

    test("{$engine}: phema:setup:fresh in production creates no database before the question is answered", function () use ($engine, $question) {
        SetupApp::run($engine, function (SetupApp $app) use ($question): void {
            $database = $app->database();
            DB::purge($database->connection);
            Engines::dropDatabase($database->engine, $database->name);
            SetupApp::production();

            SetupApp::artisan('phema:setup:fresh', $database)
                ->expectsConfirmation($question, 'no')
                ->assertExitCode(1);

            expect(fn () => SetupApp::schema($database)->getTables())->toThrow(Exception::class);
        });
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('a migrations() that cannot be recorded drops nothing', function (string $body, ?string $thrown) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($body, $thrown): void {
            $database = $app->database();
            SetupApp::precious($database);
            config(['phema.schema_file' => $app->file('bad.php', <<<PHP
                <?php

                return new class extends Phema\PhemaSchema
                {
                    public function definition(): void {}

                    public function migrations(): array
                    {
                        {$body}
                    }
                };
                PHP)]);
            $run = fn (): int => Artisan::call('phema:setup:fresh', ['--database' => $database->connection]);

            if ($thrown === null) {
                expect($run())->toBe(1)->and(Artisan::output())->toContain('must return a list of names');
            } else {
                expect($run)->toThrow(RuntimeException::class, $thrown);
            }

            expect(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');
        });
    })->with([
        'it throws' => ["throw new RuntimeException('Broken list.');", 'Broken list.'],
        'it returns other than names' => ['return [1];', null],
    ]);

    test('a prohibited phema:setup:fresh shows no scope and creates no database', function (string $command) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($command): void {
            $database = $app->database();
            DB::purge($database->connection);
            Engines::dropDatabase($database->engine, $database->name);

            try {
                $command::prohibit();
                $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection, '--force' => true, '--quiet' => true]);
                $output = Artisan::output();
            } finally {
                $command::prohibit(false);
            }

            expect($exit)->toBe(1)
                ->and($output)->toContain('prohibited')
                ->and($output)->not->toContain('This will drop')
                ->and(is_file(Engines::sqliteDatabasePath($database->name)))->toBeFalse();
        });
    })->with(['db:wipe' => [WipeCommand::class], 'migrate:fresh' => [FreshCommand::class]]);
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('phema:setup:fresh does not start a wipe without a current schema', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database('a', ['search_path' => 'phema_missing_schema']);

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('current_schema() is null')
                ->and(str_contains($output, 'Dropped all tables'))->toBeFalse()
                ->and(str_contains($output, 'after the wipe began'))->toBeFalse();
        });
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('phema:setup:fresh drops nothing while another process writes to a SQLite database', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database('a', ['busy_timeout' => 50]);
            SetupApp::precious($database);
            $writer = new PDO('sqlite:'.Engines::sqliteDatabasePath($database->name));
            $writer->exec('begin immediate');
            $writer->exec("insert into precious values ('uncommitted')");

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection]);
            $output = Artisan::output();
            $writer->exec('rollback');

            expect($exit)->toBe(1)
                ->and($output)->toContain('Nothing was dropped')
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');
        });
    });

    test('phema:setup:fresh leaves a SQLite database in WAL mode', function (bool $fails) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($fails): void {
            $database = $app->database();
            DB::connection($database->connection)->statement('pragma journal_mode = wal');

            if ($fails) {
                $app->file('migrations/2024_03_01_000000_broken.php', <<<'PHP'
                    <?php

                    return new class extends Illuminate\Database\Migrations\Migration
                    {
                        public function up(): void
                        {
                            throw new RuntimeException('Broken migration.');
                        }
                    };
                    PHP);
            }

            expect(Artisan::call('phema:setup:fresh', ['--database' => $database->connection]))->toBe($fails ? 1 : 0);
            DB::purge($database->connection);
            expect(DB::connection($database->connection)->scalar('pragma journal_mode'))->toBe('wal');
        });
    })->with(['after it succeeded' => false, 'after it failed' => true]);

    test('phema:setup:fresh compares host and port of the wipe and the load', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            SetupApp::precious($database);
            // The same file, said to be on another server: only the endpoint differs.
            config(['database.connections.elsewhere' => [
                ...(array) config("database.connections.{$database->connection}"),
                'host' => 'elsewhere',
            ]]);

            try {
                Migrator::resolveConnectionsUsing(fn () => DB::connection('elsewhere'));
                $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection]);
                $output = Artisan::output();
            } finally {
                (new ReflectionProperty(Migrator::class, 'connectionResolverCallback'))->setValue(null, null);
                DB::purge('elsewhere');
            }

            expect($exit)->toBe(1)
                ->and($output)->toContain('different databases')
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');
        });
    });
}

foreach ($plan->run as $engine) {
    // SQL Server offers no missing database, as migrate does not there.
    if ($engine !== 'sqlsrv') {
        test("{$engine}: phema:setup:fresh says again what it will drop once a missing database exists", function () use ($engine) {
            SetupApp::run($engine, function (SetupApp $app): void {
                $database = $app->database();
                DB::purge($database->connection);
                Engines::dropDatabase($database->engine, $database->name);

                $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection, '--force' => true]);
                $output = Artisan::output();
                $scopes = explode('This will drop', $output);

                expect($exit)->toBe(0)
                    ->and($scopes)->toHaveCount(3)
                    ->and($scopes[1])->toContain('could not be asked')
                    ->and($scopes[2])->toContain($database->name)
                    ->and(str_contains($scopes[2], 'could not be asked'))->toBeFalse();
            });
        });
    }
}

foreach ($plan->skip as $engine => $reason) {
    test("{$engine}: phema:setup:fresh")->skip($reason);
}
