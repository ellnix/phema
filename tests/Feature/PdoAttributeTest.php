<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\SessionSettings;
use Phema\Tests\Support\Ddl;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SqlServer;
use Phema\Tests\Support\SqlServerEngine;
use Phema\Tests\Support\TestDatabase;

/*
 * An application's PDO attributes can turn NULL and the empty string into each
 * other and change the case of column names. Neither may change what Phema does.
 */
// Until the release that supports it, only a test registers SQL Server.
beforeEach(fn () => SqlServerEngine::register());

$plan = Engines::only('sqlite', 'pgsql', 'mysql', 'mariadb', 'sqlsrv');

if ($plan->run === []) {
    foreach ($plan->skip as $reason) {
        test('the PDO attributes')->skip($reason);
    }

    return;
}

$attributes = [
    'nulls to empty strings' => [PDO::ATTR_ORACLE_NULLS, PDO::NULL_TO_STRING],
    'empty strings to nulls' => [PDO::ATTR_ORACLE_NULLS, PDO::NULL_EMPTY_STRING],
    'upper case names' => [PDO::ATTR_CASE, PDO::CASE_UPPER],
];

/**
 * @param  Closure(TestDatabase, TestDatabase, string): void  $test  Given a database with tables, an empty one and the file's path.
 */
function withAttributeDatabases(string $engine, Closure $test): void
{
    $key = match ($engine) {
        'sqlite' => 'integer primary key autoincrement',
        'pgsql' => 'serial primary key',
        'sqlsrv' => 'int identity primary key',
        default => 'int auto_increment primary key',
    };
    // SQLite keeps no length, so a schema with one cannot be dumped from it.
    $string = match ($engine) {
        'sqlite' => 'varchar',
        'sqlsrv' => 'nvarchar(20)',
        default => 'varchar(20)',
    };
    $number = $engine === 'sqlite' ? 'integer' : 'int';
    $databases = [];
    config(['phema.schema_file' => $path = sys_get_temp_dir().'/phema-'.bin2hex(random_bytes(6)).'.php']);

    try {
        $databases[] = $from = TestDatabase::fresh($engine, 'a');
        $databases[] = $to = TestDatabase::fresh($engine, 'b');
        Ddl::run(DB::connection($from->connection), "create table migrations (id {$key}, migration {$string} not null, batch {$number} not null);"
            ."insert into migrations (migration, batch) values ('2026_01_01_create', 1);"
            ."create table parent (id {$key}, name {$string} default '' not null, note {$string});"
            ."create table child (id {$key}, parent_id {$number}, foreign key (parent_id) references parent (id));");

        $test($from, $to, $path);
    } finally {
        @unlink($path);
        TestDatabase::dropAll($databases);
    }
}

/**
 * Sets an attribute as an application does, which also holds for the PDO of a
 * reconnect, such as the one after db:wipe.
 */
function configureAttribute(TestDatabase $database, int $attribute, int $value): void
{
    config(["database.connections.{$database->connection}.options" => [$attribute => $value]]);
    DB::purge($database->connection);
}

/**
 * Gives the database a PDO that refuses something about the two attributes, on
 * every connect, as commands such as db:wipe reconnect.
 *
 * @param  string  $refuses  "tell" their values, or set them, by "throw" or by returning "false".
 */
function refusingPdo(TestDatabase $database, string $refuses, int $attribute, int $value): void
{
    DB::extend($database->connection, function (array $config, string $name) use ($refuses, $attribute, $value): Connection {
        $text = fn (string $key): string => is_scalar($config[$key] ?? null) ? (string) $config[$key] : '';
        $dsn = match ($config['driver']) {
            'sqlite' => "sqlite:{$text('database')}",
            'sqlsrv' => "sqlsrv:Server={$text('host')},{$text('port')};Database={$text('database')};APP={$text('appname')};TrustServerCertificate=1",
            default => ($config['driver'] === 'pgsql' ? 'pgsql' : 'mysql').":host={$text('host')};port={$text('port')};dbname={$text('database')}",
        };
        $pdo = new class($dsn, $text('username'), $text('password')) extends PDO
        {
            public string $refuses = '';

            public function getAttribute(int $attribute): mixed
            {
                if ($this->refuses === 'tell' && in_array($attribute, [PDO::ATTR_CASE, PDO::ATTR_ORACLE_NULLS], true)) {
                    throw new PDOException('This driver does not tell that attribute.');
                }

                return parent::getAttribute($attribute);
            }

            public function setAttribute(int $attribute, mixed $value): bool
            {
                if ($this->refuses !== '' && in_array($attribute, [PDO::ATTR_CASE, PDO::ATTR_ORACLE_NULLS], true)) {
                    return $this->refuses === 'false' ? false : throw new PDOException('This driver does not set that attribute.');
                }

                return parent::setAttribute($attribute, $value);
            }
        };
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute($attribute, $value);
        $pdo->refuses = $refuses;

        return app(ConnectionFactory::class)->make($config, $name)->setPdo($pdo)->setReadPdo(null);
    });
    DB::purge($database->connection);
}

/**
 * @param  array<string, mixed>  $options
 * @return array{int, string} The exit code and the output.
 */
function commandOutput(string $command, TestDatabase $database, array $options = []): array
{
    $exit = Artisan::call($command, ['--database' => $database->connection] + $options);

    return [$exit, Artisan::output()];
}

foreach ($plan->run as $engine) {
    it("writes the same {$engine} file and reports the same problems", function (int $attribute, int $value) use ($engine) {
        withAttributeDatabases($engine, function (TestDatabase $from, TestDatabase $to, string $path) use ($attribute, $value): void {
            $connection = DB::connection($from->connection);
            expect(commandOutput('phema:dump', $from)[0])->toBe(0);
            $file = file_get_contents($path);
            unlink($path);

            $connection->getPdo()->setAttribute($attribute, $value);

            expect(commandOutput('phema:dump', $from)[0])->toBe(0)
                ->and(file_get_contents($path))->toBe($file)
                ->and($connection->getPdo()->getAttribute($attribute))->toBe($value);

            $connection->getPdo()->setAttribute($attribute, PDO::NULL_NATURAL);
            Ddl::run($connection, 'create view seen as select name from parent');
            $problems = commandOutput('phema:dump', $from);
            $connection->getPdo()->setAttribute($attribute, $value);

            expect($problems[0])->toBe(1)
                ->and(commandOutput('phema:dump', $from))->toBe($problems)
                ->and($connection->getPdo()->getAttribute($attribute))->toBe($value);
        });
    })->with($attributes);

    it("loads {$engine} the same, by phema:load", function (int $attribute, int $value) use ($engine) {
        withAttributeDatabases($engine, function (TestDatabase $from, TestDatabase $to, string $path) use ($attribute, $value): void {
            commandOutput('phema:dump', $from);
            $file = file_get_contents($path);
            $connection = DB::connection($to->connection);
            $connection->getPdo()->setAttribute($attribute, $value);

            expect(commandOutput('phema:load', $to))->toMatchArray([0 => 0])
                ->and($connection->getPdo()->getAttribute($attribute))->toBe($value)
                ->and(commandOutput('phema:dump', $to)[0])->toBe(0)
                ->and(file_get_contents($path))->toBe($file);
        });
    })->with($attributes);

    // Refusing after the wipe would cost the old tables. Artisan::call() throws for an
    // error that a command does not print itself.
    it("refuses {$engine} with a PDO that will not set an attribute, before anything changes", function (string $command, bool $quiet, int $attribute, int $value, string $refuses) use ($engine) {
        withAttributeDatabases($engine, function (TestDatabase $from, TestDatabase $to) use ($command, $quiet, $attribute, $value, $refuses): void {
            commandOutput('phema:dump', $from);
            Ddl::run(DB::connection($to->connection), 'create table old (a int)');
            config(['database.connections.untouched' => config("database.connections.{$to->connection}")]);
            refusingPdo($to, $refuses, $attribute, $value);

            [$exit, $output] = commandOutput($command, $to, $quiet ? ['--quiet' => true] : []);
            $output = (string) preg_replace('/\s+/', ' ', $output);
            $name = $attribute === PDO::ATTR_CASE ? 'PDO::ATTR_CASE' : 'PDO::ATTR_ORACLE_NULLS';

            $schema = DB::connection('untouched')->getSchemaBuilder();

            expect($exit)->toBe(1)
                ->and(substr_count($output, 'ERROR'))->toBe(1)
                ->and($output)->toContain("PDO will not change {$name}")
                ->and(str_contains($output, 'Nothing was dropped.'))->toBe($command === 'phema:setup:fresh')
                // Without a schema, MySQL and MariaDB list the tables of every database.
                ->and(array_column($schema->getTables($schema->getCurrentSchemaName()), 'name'))->toBe(['old']);

            DB::purge('untouched');
        });
    })->with([
        'load' => ['phema:load', false],
        'quiet load' => ['phema:load', true],
        'setup' => ['phema:setup', false],
        'setup afresh' => ['phema:setup:fresh', false],
    ])->with([
        'empty strings to nulls' => [PDO::ATTR_ORACLE_NULLS, PDO::NULL_EMPTY_STRING],
        'lower case names' => [PDO::ATTR_CASE, PDO::CASE_LOWER],
    ])->with(['by throwing' => 'throw', 'by returning false' => 'false']);

    // Laravel's migrate runs after the load and may not cope with upper case names; Phema's part has to.
    it("finishes its own part of a {$engine} setup with upper case names", function () use ($engine) {
        withAttributeDatabases($engine, function (TestDatabase $from, TestDatabase $to): void {
            commandOutput('phema:dump', $from);
            configureAttribute($to, PDO::ATTR_CASE, PDO::CASE_UPPER);

            try {
                commandOutput('phema:setup', $to);
            } catch (Throwable) {
                // Laravel's own failure, if any.
            }

            expect(Artisan::output())->toContain('2 tables created and 1 migration recorded');
        });
    });

    // With upper case names, Laravel's own migrate or db:wipe fails, which the setup commands run.
    it("sets {$engine} up and afresh", function (int $attribute, int $value) use ($engine) {
        withAttributeDatabases($engine, function (TestDatabase $from, TestDatabase $to, string $path) use ($attribute, $value): void {
            commandOutput('phema:dump', $from);

            configureAttribute($to, $attribute, $value);

            foreach (['phema:setup', 'phema:setup:fresh'] as $command) {
                [$exit, $output] = commandOutput($command, $to);

                expect([$command, $exit, $output])->toBe([$command, 0, $output]);
            }
        });
    })->with(array_slice($attributes, 0, 2));
}

// The names from the config are compared as the server does, which takes queries of their own.
foreach (array_intersect($plan->run, ['mysql', 'mariadb']) as $engine) {
    it("finds {$engine} names configured in capitals", function (int $attribute, int $value) use ($engine) {
        // The server is asked how it lowercases a letter outside ASCII.
        $settings = ['prefix' => 'Pre_Ü_'];
        $from = TestDatabase::fresh($engine, 'a', $settings);
        $to = TestDatabase::fresh($engine, 'b', $settings);
        config(['phema.schema_file' => $path = sys_get_temp_dir().'/phema-'.bin2hex(random_bytes(6)).'.php']);

        try {
            $connection = DB::connection($from->connection);
            $folds = ! in_array($connection->scalar('select @@lower_case_table_names'), [0, '0'], true);
            Ddl::run($connection, 'create table Pre_Ü_Users (id int primary key);'
                .'create table Pre_Ü_Skipped (id int primary key);'
                .'create table Pre_Ü_Schema_Log (id int auto_increment primary key, migration varchar(255) not null, batch int not null);'
                ."insert into Pre_Ü_Schema_Log (migration, batch) values ('2026_01_01_create', 1);");
            // Where the server ignores case, so may the config.
            config([
                'database.migrations' => ['table' => $folds ? 'SCHEMA_LOG' : 'Schema_Log'],
                'phema.ignore' => [$folds ? 'table:SKIPPED' : 'table:Skipped'],
            ]);

            expect(commandOutput('phema:dump', $from)[0])->toBe(0);
            $file = (string) file_get_contents($path);
            unlink($path);
            configureAttribute($from, $attribute, $value);
            configureAttribute($to, $attribute, $value);

            expect($file)->toContain("'2026_01_01_create'")
                ->and(substr_count($file, 'Schema::create('))->toBe(1)
                ->and(commandOutput('phema:dump', $from)[0])->toBe(0)
                ->and(file_get_contents($path))->toBe($file);

            // With upper case names, db:wipe fails on its own.
            $commands = $value === PDO::CASE_UPPER && $attribute === PDO::ATTR_CASE
                ? ['phema:load']
                : ['phema:load', 'phema:setup:fresh'];

            foreach ($commands as $command) {
                [$exit, $output] = commandOutput($command, $to);

                expect([$command, $exit, $output])->toBe([$command, 0, $output])
                    ->and($output)->toContain('1 table created and 1 migration recorded')
                    ->and($output)->not->toContain('untouched');
            }
        } finally {
            @unlink($path);
            TestDatabase::dropAll([$from, $to]);
        }
    })->with([...$attributes, 'lower case names' => [PDO::ATTR_CASE, PDO::CASE_LOWER]]);
}

foreach (array_intersect($plan->run, ['mysql', 'mariadb']) as $engine) {
    // A server that ignores case reports the database in lower case, which setup:fresh has to see through.
    it("sets {$engine} up afresh in a database configured in other capitals", function (int $attribute, int $value) use ($engine) {
        withAttributeDatabases($engine, function (TestDatabase $from, TestDatabase $to, string $path) use ($attribute, $value): void {
            expect(commandOutput('phema:dump', $from)[0])->toBe(0);
            $name = "{$to->name}_Ü";
            $connection = DB::connection($to->connection);
            $connection->statement("create database `{$name}`");

            try {
                config(["database.connections.{$to->connection}.database" => $name]);
                configureAttribute($to, $attribute, $value);
                [$exit, $output] = commandOutput('phema:setup:fresh', $to);

                expect([$exit, $output])->toBe([0, $output]);
            } finally {
                DB::connection($from->connection)->statement("drop database `{$name}`");
                DB::purge($to->connection);
            }
        });
    })->with([...array_slice($attributes, 0, 2), 'lower case names' => [PDO::ATTR_CASE, PDO::CASE_LOWER]]);
}

foreach (array_diff($plan->run, ['sqlite']) as $engine) {
    // The PDO that replaces a lost one has the config's attributes again.
    it("dumps {$engine} after the connection was lost, with attributes from the config", function () use ($engine) {
        $database = TestDatabase::fresh($engine, 'a', ['options' => [PDO::ATTR_ORACLE_NULLS => PDO::NULL_TO_STRING]]);
        $other = TestDatabase::fresh($engine, 'b');
        config(['phema.schema_file' => $path = sys_get_temp_dir().'/phema-'.bin2hex(random_bytes(6)).'.php']);

        try {
            $connection = DB::connection($database->connection);
            Ddl::run($connection, 'create table t (a int)');
            [$id, $kill] = match ($engine) {
                'pgsql' => ['select pg_backend_pid()', 'select pg_terminate_backend(?, 5000)'],
                // A new session may get the number of the one that was ended, so the connection is told by its own id.
                'sqlsrv' => ['select convert(nvarchar(36), connection_id) from sys.dm_exec_connections where session_id = @@spid and parent_connection_id is null', null],
                default => ['select connection_id()', 'kill ?'],
            };
            $lost = $connection->scalar($id, [], false);

            if ($kill === null) {
                // SQL Server's kill takes the session's number, and no parameter.
                $session = $connection->scalar('select @@spid', [], false);
                SqlServer::run(DB::connection($other->connection), 'kill '.(is_numeric($session) ? (int) $session : 0));
            } else {
                DB::connection($other->connection)->statement($kill, [$lost]);
            }

            expect(commandOutput('phema:dump', $database)[0])->toBe(0)
                ->and($connection->scalar($id, [], false))->not->toBe($lost)
                ->and($connection->getPdo()->getAttribute(PDO::ATTR_ORACLE_NULLS))->toBe(PDO::NULL_TO_STRING);
        } finally {
            @unlink($path);
            TestDatabase::dropAll([$database, $other]);
        }
    });
}

if (in_array('pgsql', $plan->run, true)) {
    it('still sees that PostgreSQL has no current schema where PDO turns NULL into an empty string', function () {
        $database = TestDatabase::fresh('pgsql', 'a', ['search_path' => 'nowhere']);

        try {
            $connection = DB::connection($database->connection);
            $connection->getPdo()->setAttribute(PDO::ATTR_ORACLE_NULLS, PDO::NULL_TO_STRING);

            expect(fn () => app(Loader::class)->check($connection))->toThrow(LoadFailed::class, 'current_schema() is null')
                ->and($connection->getPdo()->getAttribute(PDO::ATTR_ORACLE_NULLS))->toBe(PDO::NULL_TO_STRING);
        } finally {
            $database->drop();
        }
    });
}

it('gives a connection its attributes back after an error', function () use ($plan) {
    $database = TestDatabase::fresh($plan->run[0], 'a');

    try {
        $connection = DB::connection($database->connection);
        $connection->getPdo()->setAttribute(PDO::ATTR_CASE, PDO::CASE_UPPER);

        expect(fn () => SessionSettings::reading($connection, fn () => throw new RuntimeException('Stop.')))->toThrow(RuntimeException::class, 'Stop.')
            ->and($connection->getPdo()->getAttribute(PDO::ATTR_CASE))->toBe(PDO::CASE_UPPER);
    } finally {
        $database->drop();
    }
});

if (in_array('sqlite', $plan->run, true)) {
    it('dumps through a PDO that will not tell its attributes', function () {
        withAttributeDatabases('sqlite', function (TestDatabase $from, TestDatabase $to, string $path): void {
            expect(commandOutput('phema:dump', $from)[0])->toBe(0);
            $file = file_get_contents($path);
            unlink($path);
            refusingPdo($from, 'tell', PDO::ATTR_CASE, PDO::CASE_NATURAL);

            expect(commandOutput('phema:dump', $from)[0])->toBe(0)
                ->and(file_get_contents($path))->toBe($file);
        });
    });

    // Rows read with other names or values than the server sends could make a wrong file.
    it('stops where PDO shows an altered attribute that it will not set', function (string $refuses) {
        withAttributeDatabases('sqlite', function (TestDatabase $from, TestDatabase $to, string $path) use ($refuses): void {
            refusingPdo($from, $refuses, PDO::ATTR_CASE, PDO::CASE_UPPER);
            [$exit, $output] = commandOutput('phema:dump', $from);

            expect($exit)->toBe(1)
                ->and(preg_replace('/\s+/', ' ', $output))->toContain('PDO::ATTR_CASE')
                ->and(is_file($path))->toBeFalse()
                ->and(DB::connection($from->connection)->getPdo()->getAttribute(PDO::ATTR_CASE))->toBe(PDO::CASE_UPPER);
        });
    })->with(['by throwing' => 'throw', 'by returning false' => 'false']);
}
