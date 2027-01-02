<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Dump\Dumper;
use Phema\Dump\DumpFailed;
use Phema\Flags;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

/**
 * Runs the test on two databases, "a" being the default connection, with a
 * table each and a schema file of its own.
 *
 * @param  Closure(TestDatabase, TestDatabase, string): void  $test
 */
function onTwoDatabases(Closure $test): void
{
    $databases = [TestDatabase::fresh(Engines::forCommands(), 'a'), TestDatabase::fresh(Engines::forCommands(), 'b')];
    [$a, $b] = $databases;
    $path = sys_get_temp_dir().'/'.$a->name.'.command.php';

    try {
        if (is_file($path)) {
            unlink($path);
        }

        config([
            'phema.schema_file' => $path,
            'phema.dumps_enabled' => true,
            'phema.ignore' => [],
            'database.default' => $a->connection,
        ]);
        Schema::connection($a->connection)->create('first', fn (Blueprint $table) => $table->increments('id'));
        Schema::connection($b->connection)->create('second', fn (Blueprint $table) => $table->increments('id'));

        $test($a, $b, $path);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }

        TestDatabase::dropAll($databases);
    }
}

/**
 * @return array{int, string}
 */
function phemaDump(?string $database = null): array
{
    $exit = Artisan::call('phema:dump', $database === null ? [] : ['--database' => $database]);

    return [$exit, Artisan::output()];
}

it('writes the file, says so, and says when nothing changed', function () {
    onTwoDatabases(function (TestDatabase $a, TestDatabase $b, string $path): void {
        [$exit, $output] = phemaDump();

        expect($exit)->toBe(0)
            ->and($output)->toContain("Schema dumped to [{$path}].")
            ->and((string) file_get_contents($path))->toContain("Schema::create('first'");

        [$exit, $output] = phemaDump();

        expect($exit)->toBe(0)->and($output)->toContain("[{$path}] is already up to date.");
    });
});

it('does nothing when dumps are disabled', function () {
    onTwoDatabases(function (TestDatabase $a, TestDatabase $b, string $path): void {
        config(['phema.dumps_enabled' => false]);

        [$exit, $output] = phemaDump();

        expect($exit)->toBe(0)
            ->and($output)->toContain('Dumps are disabled')
            ->and(is_file($path))->toBeFalse();
    });
});

it('lists every problem, keeps the old file and exits 1', function () {
    onTwoDatabases(function (TestDatabase $a, TestDatabase $b, string $path): void {
        phemaDump();
        $old = file_get_contents($path);
        $connection = DB::connection($a->connection);
        $connection->statement('create view "<report>" as select 1 as one');
        $connection->statement('create table second (id integer primary key, n integer check (n > 0))');

        [$exit, $output] = phemaDump();

        $sqlServer = $a->engine === 'sqlsrv';

        expect($exit)->toBe(1)
            ->and(file_get_contents($path))->toBe($old)
            ->and($output)->toContain(implode("\n", [
                "Phema cannot describe 2 parts of this database. {$path} was not changed.",
                '',
                '  check:second.1   '.($sqlServer ? 'is a check constraint other than an enum' : 'check constraints other than enums are not supported'),
                '  view:<report>    views are not supported',
                '',
                'To leave them out, add these keys to "ignore" in config/phema.php.',
                // Laravel's has none for SQL Server.
                ...($sqlServer ? [] : ["If your application depends on them, use Laravel's schema:dump instead."]),
            ]));
    });
});

it('lists what "ignore" left out', function () {
    onTwoDatabases(function (TestDatabase $a, TestDatabase $b, string $path): void {
        DB::connection($a->connection)->statement('create table skipped (a integer)');
        config(['phema.ignore' => ['table:skip*']]);

        [$exit, $output] = phemaDump();

        expect($exit)->toBe(0)
            ->and($output)->toContain("Left out by \"ignore\":\n  table:skipped")
            ->and((string) file_get_contents($path))->not->toContain('skipped');
    });
});

it('counts the tables without the prefix', function () {
    onTwoDatabases(function (TestDatabase $a, TestDatabase $b, string $path): void {
        $name = $a->connection;
        config(["database.connections.{$name}.prefix" => 'app_']);
        DB::purge($name);
        DB::connection($name)->statement('create table app_posts (a integer)');

        [$exit, $output] = phemaDump();

        expect($exit)->toBe(0)
            ->and($output)->toContain('1 table without the [app_] prefix is not in the file.')
            ->and((string) file_get_contents($path))->toContain("Schema::create('posts'");
    });
});

it('dumps the connection named by --database, and two in one process', function () {
    onTwoDatabases(function (TestDatabase $a, TestDatabase $b, string $path): void {
        [$exit] = phemaDump($b->connection);

        expect($exit)->toBe(0)
            ->and((string) file_get_contents($path))->toContain("'second'")
            ->and((string) file_get_contents($path))->not->toContain("'first'");

        phemaDump($a->connection);

        expect((string) file_get_contents($path))->toContain("'first'")
            ->and((string) file_get_contents($path))->not->toContain("'second'");
    });
});

it('explains an expected error in one message without a stack trace', /** @param Closure(): ?string $arrange */ function (Closure $arrange, string $message) {
    onTwoDatabases(function (TestDatabase $a, TestDatabase $b, string $path) use ($arrange, $message): void {
        $database = $arrange();

        [$exit, $output] = phemaDump(is_string($database) ? $database : null);

        expect($exit)->toBe(1)
            ->and($output)->toContain($message)
            ->and($output)->not->toContain('#0 ')
            ->and(is_file($path))->toBeFalse();
    });
})->with([
    'an unknown connection' => [fn () => 'nowhere', 'Database connection [nowhere] not configured.'],
    'an unsupported driver' => [function () {
        DB::extend('odd', fn () => new Connection(fn () => new PDO('sqlite::memory:'), '', '', ['driver' => 'odd']));
        config(['database.connections.odd' => ['driver' => 'odd']]);

        return 'odd';
    }, 'Phema does not support the [odd] database driver.'],
    'an unreadable database' => [function () {
        config(['database.connections.gone' => ['driver' => 'sqlite', 'database' => '/nowhere/gone.sqlite']]);

        return 'gone';
    }, 'does not exist'],
    'a bad ignore setting' => [function () {
        config(['phema.ignore' => 'table:x']);

        return null;
    }, 'must be a list of strings'],
]);

it('can be used without the command, throwing every problem', function () {
    onTwoDatabases(function (TestDatabase $a, TestDatabase $b, string $path): void {
        $connection = DB::connection($a->connection);

        expect(app(Dumper::class)->dump($connection)->tables)->toHaveCount(1)
            ->and(is_file($path))->toBeTrue();

        $connection->statement('create view report as select 1 as one');

        expect(fn () => app(Dumper::class)->dump($connection))->toThrow(DumpFailed::class, 'view:report');
    });
});

it('dumps an empty database', function () {
    onTwoDatabases(function (TestDatabase $a, TestDatabase $b, string $path): void {
        DB::connection($a->connection)->statement('drop table first');

        [$exit] = phemaDump();

        expect($exit)->toBe(0)
            ->and((string) file_get_contents($path))->toContain('public function definition(): void {}');
    });
});

it('leaves everything outside the prefix to its owner', function (bool $prefixIndexes, string $name) {
    onTwoDatabases(function (TestDatabase $a, TestDatabase $b, string $path) use ($prefixIndexes, $name): void {
        config(["database.connections.{$a->connection}.prefix" => 'app_']);
        config(["database.connections.{$a->connection}.prefix_indexes" => $prefixIndexes]);
        DB::purge($a->connection);
        $connection = DB::connection($a->connection);
        // The builder puts the prefix into the index's name only where "prefix_indexes" says so.
        Schema::connection($a->connection)->create('posts', fn (Blueprint $table) => $table->integer('a')->unique());
        $trigger = fn (string $name, string $table): string => $a->engine === 'sqlsrv'
            ? "create trigger {$name} on {$table} after insert as select 1"
            : "create trigger {$name} after insert on {$table} begin select 1; end";
        $connection->statement($trigger('theirs', 'first'));

        [$exit] = phemaDump();

        expect($exit)->toBe(0)
            ->and((string) file_get_contents($path))->toContain("\$table->unique(['a'], '{$name}');");

        $connection->statement($trigger('ours', 'app_posts'));

        $output = phemaDump()[1];

        expect($output)->toContain('trigger:posts.ours')
            ->and($output)->not->toContain('theirs');
    });
})->with([[true, 'app_posts_a_unique'], [false, 'posts_a_unique']]);

it('reads the migration names from the configured table', function (string|array $setting) {
    onTwoDatabases(function (TestDatabase $a, TestDatabase $b, string $path) use ($setting): void {
        config(['database.migrations' => $setting]);
        Schema::connection($a->connection)->create('history', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('migration');
            $table->integer('batch');
        });
        DB::connection($a->connection)->insert("insert into history (migration, batch) values ('2024_01_01_000000_create_first', 1)");

        [$exit] = phemaDump();

        expect($exit)->toBe(0)
            ->and((string) file_get_contents($path))->toContain("'2024_01_01_000000_create_first'")
            ->and((string) file_get_contents($path))->not->toContain("create('history'");
    });
})->with([
    'a name' => ['history'],
    'the array form' => [['table' => 'history']],
]);

if (Engines::forCommands() === 'sqlite') {
    it('says which SQLite it needs', function () {
        onTwoDatabases(function (TestDatabase $a, TestDatabase $b, string $path): void {
            DB::extend('old', fn () => new class(DB::connection($a->connection)->getPdo(), '', '', ['driver' => 'sqlite']) extends SQLiteConnection
            {
                public function getServerVersion(): string
                {
                    return '3.36.0';
                }
            });
            config(['database.connections.old' => ['driver' => 'sqlite']]);

            [$exit, $output] = phemaDump('old');

            expect($exit)->toBe(1)
                ->and($output)->toContain('Phema needs SQLite 3.37 or newer; this is 3.36.0.')
                ->and(is_file($path))->toBeFalse();
        });
    });
}

it('treats "off" and "no" in the config as disabled', function (mixed $setting) {
    onTwoDatabases(function (TestDatabase $a, TestDatabase $b, string $path) use ($setting): void {
        config(['phema.dumps_enabled' => $setting]);

        [$exit, $output] = phemaDump();

        expect($exit)->toBe(0)
            ->and($output)->toContain('Dumps are disabled')
            ->and(is_file($path))->toBeFalse();
    });
})->with(['off', 'no', 'false', '0', '', false, null]);

it('shows names as they are in a failure, and what "ignore" left out', function () {
    onTwoDatabases(function (TestDatabase $a, TestDatabase $b, string $path): void {
        config(['phema.ignore' => ['view:skipped*']]);
        $connection = DB::connection($a->connection);
        $connection->statement("create view \"a<info>b\nc\" as select 1 as one");
        $connection->statement("create view \"skipped\nview\" as select 1 as one");
        $connection->statement('create table t (a integer)');
        // SQL Server has no index on an expression; a filtered one cannot be written either.
        [$index, $trigger, $reason] = $a->engine === 'sqlsrv'
            ? ['create index on_expression on t (a) where a > 0', 'create trigger upper on T after insert as select 1', 'has a filter']
            : ['create index on_expression on t (abs(a))', 'create trigger upper after insert on T begin select 1; end', 'is on an expression'];
        $connection->statement($index);
        $connection->statement($trigger);

        [$exit, $output] = phemaDump();

        expect($exit)->toBe(1)
            ->and($output)->toContain('view:a<info>b\nc        views are not supported')
            ->and($output)->toContain($reason)
            ->and($output)->toContain('trigger:t.upper')
            ->and($output)->toContain("Left out by \"ignore\":\n  view:skipped\\nview");
    });
});

it('refuses a setting that is neither on nor off', function () {
    onTwoDatabases(function (TestDatabase $a, TestDatabase $b, string $path): void {
        config(['phema.dumps_enabled' => 'disabled']);

        [$exit, $output] = phemaDump();

        expect($exit)->toBe(1)
            ->and($output)->toContain('The [phema.dumps_enabled] configuration value must be true or false.')
            ->and(is_file($path))->toBeFalse();
    });
});

it('reads both on/off settings the same way', function (string $key) {
    config([$key => 'no']);
    expect(app(Flags::class)->isOn($key))->toBeFalse();

    config([$key => 'on']);
    expect(app(Flags::class)->isOn($key))->toBeTrue();
})->with(['phema.dumps_enabled', 'phema.auto_dump_on_migration']);

it('shows a schema file inside the application relative to it', function () {
    onTwoDatabases(function (TestDatabase $a, TestDatabase $b): void {
        config(['phema.schema_file' => 'phema-test/schema.php']);

        try {
            [, $dumped] = phemaDump();
            DB::connection($b->connection)->statement('drop table second');
            Artisan::call('phema:load', ['--database' => $b->connection]);

            expect($dumped)->toContain('Schema dumped to [phema-test/schema.php].')
                ->and(Artisan::output())->toContain('Loaded [phema-test/schema.php]');
        } finally {
            (new Filesystem)->deleteDirectory(base_path('phema-test'));
        }
    });
});
