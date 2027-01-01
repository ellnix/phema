<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Phema\ServerNames;
use Phema\Testing\PrepareTestDatabase;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SetupApp;
use Phema\Tests\Support\SqlServer;
use Phema\Tests\Support\TestDatabase;
use Phema\Translate\Ignore;

/*
 * Which database and schema the commands work on, and how names compare there.
 */

$plan = Engines::only('sqlsrv');

/** Whether the server takes the two for one name. */
function serverSays(TestDatabase $database, string $name, string $other): bool
{
    $found = DB::connection($database->connection)->scalar(
        "select iif(N'{$name}' collate catalog_default = N'{$other}', 1, 0)",
    );

    return in_array($found, [1, '1'], true);
}

foreach ($plan->run as $engine) {
    test("{$engine}: names compare as the collation has it", function (string $collation, array $pairs) {
        /** @var list<array{string, string, bool}> $pairs */
        $database = SqlServer::collated($collation);

        try {
            $names = new ServerNames(DB::connection($database->connection));

            foreach ($pairs as [$name, $other, $same]) {
                expect([$name, $other, $names->same($name, $other)])->toBe([$name, $other, $same])
                    ->and([$name, $other, serverSays($database, $name, $other)])->toBe([$name, $other, $same]);
            }
        } finally {
            $database->drop();
        }
    })->with([
        'ignoring case' => ['SQL_Latin1_General_CP1_CI_AS', [['Applied', 'applied', true], ['Été', 'été', true], ['I', 'i', true], ['e', 'é', false]]],
        'telling case apart' => ['Latin1_General_CS_AS', [['Applied', 'applied', false], ['Été', 'été', false], ['I', 'i', false]]],
        'binary' => ['Latin1_General_BIN2', [['Applied', 'applied', false], ['I', 'i', false]]],
        'Turkish' => ['Turkish_CI_AS', [['I', 'i', false], ['I', 'ı', true], ['İ', 'i', true], ['ID', 'id', false], ['Ada', 'ada', true]]],
    ]);

    test("{$engine}: lower case is the server's for every letter", function (string $collation) {
        // UTF-8 collations came with 2019; before it the same one without is the nearest. Asked of
        // "master", as a session in the database would keep its collation from being changed.
        $major = SqlServer::master()->scalar("select cast(serverproperty('ProductMajorVersion') as int)");

        if (is_numeric($major) && $major < 15) {
            $collation = str_replace('_UTF8', '', $collation);
        }

        $database = SqlServer::collated($collation);

        try {
            $connection = DB::connection($database->connection);
            $all = implode('', array_map(
                static fn (int $code): string => mb_chr($code, 'UTF-8'),
                [...range(1, 0xD7FF), ...range(0xE000, 0xFFFF)],
            ));
            $bytes = bin2hex(mb_convert_encoding($all, 'UTF-16LE', 'UTF-8'));
            $hex = $connection->scalar("select convert(varchar(max), convert(varbinary(max), lower(convert(nvarchar(max), 0x{$bytes}) collate catalog_default)), 2)");
            assert(is_string($hex));

            expect((new ServerNames($connection))->lower($all) === mb_convert_encoding((string) hex2bin($hex), 'UTF-8', 'UTF-16LE'))->toBeTrue();
        } finally {
            $database->drop();
        }
    })->with(['SQL_Latin1_General_CP1_CI_AS', 'Turkish_CI_AS', 'Latin1_General_100_CI_AS_SC_UTF8']);

    test("{$engine}: the prefix, the migrations table and the ignore setting match as the server's names do", function (string $collation, string $there, string $configured, bool $same) {
        SetupApp::run('sqlsrv', function () use ($collation, $there, $configured, $same): void {
            $database = SqlServer::collated($collation);

            try {
                // Made by hand: Laravel would keep the name it was first given.
                $connection = DB::connection($database->connection);
                SqlServer::run($connection, "create table {$there}applied (id int identity primary key, migration nvarchar(255) not null, batch int not null)");
                $connection->statement('create table unrelated (id int)');

                config(["database.connections.{$database->connection}.prefix" => $configured, 'database.migrations' => 'Applied']);
                DB::purge($database->connection);
                $exit = Artisan::call('phema:load', ['--database' => $database->connection, '--force' => true]);
                $output = Artisan::output();

                expect($exit)->toBe(0)
                    ->and($output)->toContain($same ? 'Left 1 table without' : 'Left 2 tables without')
                    ->toContain('2 tables created and 2 migrations recorded');

                // One migrations table where the server takes the names for one, else two.
                $tables = array_column(DB::connection($database->connection)->getSchemaBuilder()->getTables(), 'name');
                expect(preg_grep('/applied$/i', $tables))->toHaveCount($same ? 1 : 2);

                $names = new ServerNames(DB::connection($database->connection));
                $ignore = new Ignore(["table:{$configured}Log*"], $names->folds() ? $names->lower(...) : null);
                expect($ignore->matches("table:{$there}logs"))->toBe($same);
            } finally {
                $database->drop();
            }
        });
    })->with([
        'ignoring case' => ['SQL_Latin1_General_CP1_CI_AS', 'in_', 'IN_', true],
        'telling case apart' => ['Latin1_General_CS_AS', 'in_', 'IN_', false],
        'binary' => ['Latin1_General_BIN2', 'in_', 'IN_', false],
        'Turkish, where I is not i' => ['Turkish_CI_AS', 'in_', 'IN_', false],
        'Turkish, where the letters agree' => ['Turkish_CI_AS', 'app_', 'App_', true],
    ]);

    test("{$engine}: a system database is refused by every command", function (string $system) {
        SetupApp::run('sqlsrv', function (SetupApp $app) use ($system): void {
            // Without rights there, so that a check that failed could not harm the server.
            SqlServer::withLogin(function (string $login, array $settings) use ($system): void {
                // So that it can open "model", and no more than that.
                SqlServer::run(SqlServer::master(), "grant connect any database to [{$login}]");
                config(['database.connections.system' => array_replace(Engines::connectionConfig('sqlsrv', $system), $settings)]);
                $named = $system;
                $count = fn (): mixed => SqlServer::master()->scalar("select count(*) from [{$named}].sys.objects where type = 'U'");
                $before = $count();

                foreach (['phema:load', 'phema:setup', 'phema:setup:fresh'] as $command) {
                    $exit = Artisan::call($command, ['--database' => 'system']);
                    $output = Artisan::output();

                    expect([$command, $exit])->toBe([$command, 1])
                        ->and($output)->toContain("system database [{$named}]");
                }

                expect(fn () => app(PrepareTestDatabase::class)->from(['--database' => 'system']))
                    ->toThrow(RuntimeException::class, "system database [{$named}]")
                    ->and($count())->toBe($before);
                DB::purge('system');
            });
        });
    })->with(['master', 'tempdb', 'model', 'msdb']);

    test("{$engine}: a connection that names no database is refused, wherever the login would lead", function (array $change) {
        /** @var array<string, mixed> $change */
        SetupApp::run('sqlsrv', function (SetupApp $app) use ($change): void {
            $database = $app->database();
            SetupApp::precious($database);
            Artisan::call('migrate:install', ['--database' => $database->connection]);

            SqlServer::withLogin(function (string $login, array $settings) use ($database, $change): void {
                SqlServer::run(SqlServer::master(), "alter login [{$login}] with default_database = [{$database->name}]");
                $admin = DB::connection($database->connection);
                SqlServer::run($admin, "create user [{$login}] for login [{$login}]");
                SqlServer::run($admin, "alter role db_owner add member [{$login}]");
                $config = array_replace(Engines::connectionConfig('sqlsrv', ''), $settings, $change);

                config(['database.connections.unnamed' => $config]);

                foreach (['phema:load' => ['--force' => true], 'phema:setup' => ['--ignore-existing-tables' => true], 'phema:setup:fresh' => []] as $command => $options) {
                    $exit = Artisan::call($command, ['--database' => 'unnamed'] + $options);
                    $output = Artisan::output();

                    expect([$command, $exit])->toBe([$command, 1])
                        ->and($output)->toContain('Set "database" on the [unnamed] connection');
                }

                expect(fn () => app(PrepareTestDatabase::class)->from(['--database' => 'unnamed']))
                    ->toThrow(RuntimeException::class, 'Set "database" on the [unnamed] connection')
                    // The login does lead there.
                    ->and(DB::connection('unnamed')->scalar('select db_name()'))->toBe($database->name)
                    ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep')
                    ->and(SetupApp::schema($database)->hasTable('load_parents'))->toBeFalse();
                DB::purge('unnamed');
            });
        });
    })->with([
        'empty' => [['database' => '']],
        'null' => [['database' => null]],
        'a url without one' => [['url' => 'sqlsrv://127.0.0.1', 'database' => '']],
    ]);

    test("{$engine}: the test trait prepares under the application's PDO attributes", function (int $attribute, int $value) {
        SetupApp::run('sqlsrv', function (SetupApp $app) use ($attribute, $value): void {
            $database = $app->database();
            config(["database.connections.{$database->connection}.options" => [$attribute => $value]]);
            DB::purge($database->connection);
            // No migration to record or to run: with upper case names Laravel's own migrator
            // cannot read the recorded ones, on any engine.
            unlink(database_path('migrations/'.SetupApp::PENDING.'.php'));
            config(['phema.schema_file' => $app->file('plain.php', <<<'PHP'
                <?php

                return new class extends Phema\PhemaSchema
                {
                    public function definition(): void
                    {
                        Illuminate\Support\Facades\Schema::create('loaded', fn ($table) => $table->id());
                    }

                    public function migrations(): array
                    {
                        return [];
                    }
                };
                PHP)]);

            // Twice: the second time there is a migrations table and something to wipe.
            foreach ([1, 2] as $run) {
                app(PrepareTestDatabase::class)->from(['--database' => $database->connection]);
            }

            expect(DB::connection($database->connection)->getPdo()->getAttribute($attribute))->toBe($value);

            config(["database.connections.{$database->connection}.options" => []]);
            DB::purge($database->connection);
            expect(SetupApp::schema($database)->hasTable('loaded'))->toBeTrue();
        });
    })->with([
        'nulls to empty strings' => [PDO::ATTR_ORACLE_NULLS, PDO::NULL_TO_STRING],
        'empty strings to nulls' => [PDO::ATTR_ORACLE_NULLS, PDO::NULL_EMPTY_STRING],
    ]);

    test("{$engine}: the current schema is the server's, also one Laravel does not see", function () {
        SetupApp::run('sqlsrv', function (SetupApp $app): void {
            $database = $app->database();

            SqlServer::withLogin(function (string $login, array $settings) use ($database): void {
                $admin = DB::connection($database->connection);
                SqlServer::run($admin, 'create schema db_app');
                SqlServer::run($admin, "create user [{$login}] for login [{$login}] with default_schema = db_app");
                SqlServer::run($admin, "alter role db_owner add member [{$login}]");
                $admin->statement('create table dbo.elsewhere (id int)');
                config(['database.connections.mine' => array_replace(Engines::connectionConfig('sqlsrv', $database->name), $settings)]);
                $schemas = fn (): array => array_column($admin->getSchemaBuilder()->getTables(), 'schema', 'name');

                // A table outside the current schema does not block.
                // Laravel leaves schemas that begin with "db_" out of its own answer.
                expect(Artisan::call('phema:setup', ['--database' => 'mine']))->toBe(0)
                    ->and($schemas()['load_parents'])->toBe('db_app')
                    ->and(Artisan::call('phema:load', ['--database' => 'mine']))->toBe(1)
                    ->and(Artisan::output())->toContain('db_app.load_parents');

                $exit = Artisan::call('phema:setup:fresh', ['--database' => 'mine']);
                $output = Artisan::output();

                expect($exit)->toBe(0)
                    ->and($output)->toContain('current schema [db_app]')->toContain('every table in every schema')
                    ->and($schemas())->not->toHaveKey('elsewhere')
                    ->and($schemas()['load_parents'])->toBe('db_app');
                DB::purge('mine');
            });
        });
    });

    test("{$engine}: a default schema that does not exist stops the commands", function () {
        SetupApp::run('sqlsrv', function (SetupApp $app): void {
            $database = $app->database();

            SqlServer::withLogin(function (string $login, array $settings) use ($database): void {
                $admin = DB::connection($database->connection);
                SqlServer::run($admin, "create user [{$login}] for login [{$login}] with default_schema = nowhere");
                SqlServer::run($admin, "alter role db_owner add member [{$login}]");
                SetupApp::precious($database);
                config(['database.connections.mine' => array_replace(Engines::connectionConfig('sqlsrv', $database->name), $settings)]);

                foreach (['phema:load', 'phema:setup', 'phema:setup:fresh'] as $command) {
                    $exit = Artisan::call($command, ['--database' => 'mine', '--force' => true]);
                    $output = Artisan::output();

                    expect([$command, $exit])->toBe([$command, 1])
                        ->and($output)->toContain('because schema_name() is null');
                }

                expect(SetupApp::table($database, 'precious')->value('value'))->toBe('keep')
                    ->and(SetupApp::schema($database)->hasTable('load_parents'))->toBeFalse();
                DB::purge('mine');
            });
        });
    });

    test("{$engine}: phema:setup:fresh takes the configured name in any case the server does", function () {
        SetupApp::run('sqlsrv', function (SetupApp $app): void {
            $database = $app->database();
            config(["database.connections.{$database->connection}.database" => strtoupper($database->name)]);
            DB::purge($database->connection);

            expect(Artisan::call('phema:setup:fresh', ['--database' => $database->connection]))->toBe(0);
        });
    });

    test("{$engine}: phema:setup:fresh refuses a connection that is in another database than configured", function () {
        SetupApp::run('sqlsrv', function (SetupApp $app): void {
            $database = $app->database('a');
            $other = $app->database('b');
            SetupApp::precious($other);
            SqlServer::run(DB::connection($database->connection), "use [{$other->name}]");

            $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('but connected to')->toContain('Nothing was dropped.')
                ->and(SetupApp::table($other, 'precious')->value('value'))->toBe('keep');
        });
    });
}

foreach ($plan->skip as $engine => $reason) {
    test("{$engine}: which database and schema the commands work on")->skip($reason);
}
