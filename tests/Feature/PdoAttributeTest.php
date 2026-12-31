<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\SessionSettings;
use Phema\Tests\Support\Ddl;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

/*
 * An application's PDO attributes can turn NULL and the empty string into each
 * other and change the case of column names. Neither may change what Phema does.
 */
$plan = Engines::only('sqlite', 'pgsql', 'mysql', 'mariadb');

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
        default => 'int auto_increment primary key',
    };
    // SQLite keeps no length, so a schema with one cannot be dumped from it.
    $string = $engine === 'sqlite' ? 'varchar' : 'varchar(20)';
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
 * @return array{int, string} The exit code and the output.
 */
function commandOutput(string $command, TestDatabase $database): array
{
    $exit = Artisan::call($command, ['--database' => $database->connection]);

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

    // With upper case names, Laravel's own migrate or db:wipe fails, which the setup commands run.
    it("sets {$engine} up and afresh", function (int $attribute, int $value) use ($engine) {
        withAttributeDatabases($engine, function (TestDatabase $from, TestDatabase $to, string $path) use ($attribute, $value): void {
            commandOutput('phema:dump', $from);

            foreach (['phema:setup', 'phema:setup:fresh'] as $command) {
                DB::connection($to->connection)->getPdo()->setAttribute($attribute, $value);
                [$exit, $output] = commandOutput($command, $to);

                expect([$command, $exit, $output])->toBe([$command, 0, $output]);
            }
        });
    })->with(array_slice($attributes, 0, 2));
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
            [$id, $kill] = $engine === 'pgsql'
                ? ['pg_backend_pid()', 'select pg_terminate_backend(?, 5000)']
                : ['connection_id()', 'kill ?'];
            $lost = $connection->scalar("select {$id}", [], false);
            DB::connection($other->connection)->statement($kill, [$lost]);

            expect(commandOutput('phema:dump', $database)[0])->toBe(0)
                ->and($connection->scalar("select {$id}", [], false))->not->toBe($lost)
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
