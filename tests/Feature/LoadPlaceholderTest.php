<?php

declare(strict_types=1);

use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Engines as PhemaEngines;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\PhemaSchema;
use Phema\Read\MySqlInspector;
use Phema\Read\SchemaReader;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SqlServerEngine;
use Phema\Tests\Support\TestDatabase;

/*
 * The file's text must reach the server as it is. PDO's prepare() looks for
 * parameters in it, and before PHP 8.4 loses track of strings at a backslash.
 */
// Until the release that supports it, only a test registers SQL Server.
beforeEach(fn () => SqlServerEngine::register());

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');

foreach ($plan->skip as $engine => $reason) {
    it("loads text that looks like parameters on {$engine}")->skip($reason);
}

foreach ($plan->run as $engine) {
    it("loads text that looks like parameters on {$engine}", function () use ($engine) {
        $database = TestDatabase::fresh($engine, 'a');
        $schema = new class extends PhemaSchema
        {
            public const array TEXT = [
                'a:x' => '? :x ??',
                'b?' => '? :x ?? \\',
                'c\\' => 'after c \\ ? :y',
                'd ??:z' => 'x\\',
                "it's" => 'it\'s ? :x \\',
                'last' => '? :x ??',
            ];

            public function definition(): void
            {
                Schema::create('t', function (Blueprint $table) {
                    $table->integer('k');

                    foreach (self::TEXT as $name => $text) {
                        $table->string($name, 100)->default($text)->comment($text);
                    }

                    $table->enum('choice', ['?', ':x', '??'])->default('??');
                    // The loader refuses a generated column on SQL Server.
                    if (Schema::getConnection()->getDriverName() !== 'sqlsrv') {
                        $table->string('made', 100)->storedAs("case when k > 0 then '? :x ??' end")->nullable();
                    }
                    $table->comment('it\'s \\ ? :x ??');
                });
            }

            public function migrations(): array
            {
                return [];
            }
        };

        try {
            $connection = DB::connection($database->connection);
            app(Loader::class)->load($connection, $schema);
            $connection->table('t')->insert(['k' => 1]);
            $row = (array) $connection->table('t')->first();
            $columns = array_column($connection->getSchemaBuilder()->getColumns('t'), 'comment', 'name');

            $made = $engine === 'sqlsrv' ? [] : ['made' => '? :x ??'];
            // pdo_sqlsrv gives numbers as strings.
            $row['k'] = is_numeric($row['k']) ? (int) $row['k'] : $row['k'];

            expect($row)->toBe(['k' => 1, ...$schema::TEXT, 'choice' => '??', ...$made]);

            // SQLite has no comments, and Laravel writes none on SQL Server.
            if (! in_array($engine, ['sqlite', 'sqlsrv'], true)) {
                expect(array_intersect_key($columns, $schema::TEXT))->toBe($schema::TEXT)
                    ->and(array_column($connection->getSchemaBuilder()->getTables(), 'comment'))->toContain('it\'s \\ ? :x ??');
            }
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

/**
 * Loads one table and returns what the load said, or null.
 */
function placeholderLoadFailure(TestDatabase $database, Closure $columns): ?string
{
    $schema = new class($columns) extends PhemaSchema
    {
        public function __construct(private readonly Closure $columns) {}

        public function definition(): void
        {
            Schema::create('t', $this->columns);
        }

        public function migrations(): array
        {
            return [];
        }
    };

    try {
        app(Loader::class)->load(DB::connection($database->connection), $schema);
    } catch (LoadFailed $exception) {
        return $exception->getMessage();
    }

    return null;
}

function placeholderDatabase(string $engine, bool $emulated): TestDatabase
{
    return TestDatabase::fresh($engine, 'a', $emulated ? ['options' => [PDO::ATTR_EMULATE_PREPARES => true]] : []);
}

// The expressions are copied from the source database, where the right to add a column is not the
// right to run SQL where the file is loaded.
foreach ($plan->run as $engine) {
    it("never runs a second statement out of an expression or a name on {$engine}", function (Closure $columns, bool $emulated) use ($engine) {
        $database = placeholderDatabase($engine, $emulated);

        try {
            placeholderLoadFailure($database, $columns);

            expect(DB::connection($database->connection)->getSchemaBuilder()->hasTable('injected'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    })->with([
        // A backslash that one engine takes literally and another for an escape.
        'a default' => [fn (Blueprint $table) => $table->string('c')->default(new Expression("('\\' || ')); create table injected (x int); -- ')"))],
        'a default after a "?"' => [fn (Blueprint $table) => $table->string('c')->default(new Expression("('? \\' || ')); create table injected (x int); -- ')"))],
        'a default in the other dialect' => [fn (Blueprint $table) => $table->string('c')->default(new Expression("(concat('\\'',')); create table injected (x int); -- '))"))],
        'a generated column' => [fn (Blueprint $table) => $table->string('c')->storedAs("'\\'')); create table injected (x int); -- '")],
        'the name of an enum column' => [fn (Blueprint $table) => $table->enum('c" in (\'z\'))); create table injected (x int); --', ['z'])],
        'a foreign key action' => [function (Blueprint $table) {
            $table->integer('k')->primary();
            $table->foreign('k')->references('k')->on('t')->onDelete('cascade; create table injected (x int); -- ?');
        }],
        'a collation name' => [fn (Blueprint $table) => $table->string('c')->collation("x'; create table injected (x int); -- ?")],
        'a closed expression' => [fn (Blueprint $table) => $table->string('c')->default(new Expression("'a')); create table injected (x int); -- ?"))],
    ])->with(['native prepares' => false, 'emulated prepares' => true]);

    // A statement goes unprepared before PHP 8.4 where PDO would rewrite it. There, and with emulated
    // prepares, a ";" in an expression cannot be told from the end of the statement.
    it("loads an expression that holds a \";\" wherever it cannot end the statement on {$engine}", function (string $default, bool $emulated) use ($engine) {
        $database = placeholderDatabase($engine, $emulated);
        // SQL Server reads the statement the same either way.
        $splits = ! in_array($engine, ['sqlite', 'sqlsrv'], true);
        $unprepared = PHP_VERSION_ID < 80400 && $splits && str_contains($default, '?');
        $refused = $unprepared || ($emulated && $splits);

        try {
            $failure = placeholderLoadFailure($database, function (Blueprint $table) use ($default) {
                $table->integer('k');
                // Printed as it is, like the expressions of a schema file.
                $table->string('c', 20)->default(DB::raw(str_contains($default, '?') ? "('a; b?')" : "('a; b')"));
            });
            $connection = DB::connection($database->connection);

            if ($refused) {
                // PHP 8.4 is only the answer where an older one is why it was sent unprepared.
                expect($failure)->toContain('table [t]', '[c]', PHP_VERSION_ID < 80400 ? 'PHP 8.4' : 'emulated prepares')
                    ->and($connection->getSchemaBuilder()->hasTable('t'))->toBeFalse();

                return;
            }

            $connection->table('t')->insert(['k' => 1]);

            expect($failure)->toBeNull()
                ->and($connection->table('t')->value('c'))->toBe($default);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    })->with(['plain' => 'a; b', 'with a "?"' => 'a; b?'])
        ->with(['native prepares' => false, 'emulated prepares' => true]);

    // MySQL and MariaDB take the prefix between backticks, which PDO does not know before 8.4.
    it("refuses a table prefix that PDO would rewrite on {$engine}", function () use ($engine) {
        $database = TestDatabase::fresh($engine, 'a', ['prefix' => 'a:x_']);

        try {
            $failure = placeholderLoadFailure($database, fn (Blueprint $table) => $table->integer('k'));
            $read = fn () => (new SchemaReader)->read(
                DB::connection($database->connection), app(PhemaEngines::class)->inspector(DB::connection($database->connection)), 'migrations',
            );

            if (PHP_VERSION_ID < 80400 && in_array($engine, ['mysql', 'mariadb'], true)) {
                expect($failure)->toContain('table prefix')
                    ->and($read)->toThrow(RuntimeException::class, 'table prefix');
            } else {
                expect($failure)->toBeNull();

                expect($read()->tables)->toHaveCount(1);
            }
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

// SQLite would run the part before a ";" in such a name and drop the rest of the table without a word.
foreach (array_intersect(['sqlite', 'pgsql', 'sqlsrv'], $plan->run) as $engine) {
    it("refuses an enum column whose name Laravel cannot write on {$engine}", function () use ($engine) {
        $database = TestDatabase::fresh($engine, 'a');

        try {
            $failure = placeholderLoadFailure($database, function (Blueprint $table) {
                $table->integer('k');
                $table->enum('a"b', ['z']);
            });

            expect($failure)->toContain('table [t]', 'a"b', 'double quote')
                ->and(DB::connection($database->connection)->getSchemaBuilder()->hasTable('t'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (array_intersect(['mysql', 'mariadb'], $plan->run) as $engine) {
    // The statements that name a table or column switch emulation on for themselves.
    it("reads names through the write connection and leaves the PDO as it was on {$engine}", function () use ($engine) {
        $database = TestDatabase::fresh($engine, 'a');
        $replica = TestDatabase::fresh($engine, 'b');

        try {
            $connection = DB::connection($database->connection);
            $connection->statement("create table `a?` (`b:c` varchar(9) default 'x?')");
            $config = config()->array("database.connections.{$database->connection}");
            config(["database.connections.{$database->connection}" => [
                ...$config, 'read' => ['database' => $replica->name], 'write' => ['database' => $database->name],
            ]]);
            DB::purge($database->connection);
            $connection = DB::connection($database->connection);
            $emulated = fn (): mixed => $connection->getPdo()->getAttribute(PDO::ATTR_EMULATE_PREPARES);
            $before = $emulated();

            // The problems come from the table definitions, and the default with a "?" from the server itself.
            $inspector = new MySqlInspector;

            expect($inspector->problems($connection))->toBe([])
                ->and(data_get($inspector->columnFacts($connection), 'a?.b:c.default'))->toBe('x?')
                ->and($emulated())->toBe($before);
        } finally {
            TestDatabase::dropAll([$database, $replica]);
        }
    });
}

if (! in_array('pgsql', $plan->run, true)) {
    return;
}

// The statements run through exec(), which would run whatever follows a string that ends early.
it('keeps a backslash before a quote inside its string on a server that reads it as an escape', function () {
    $database = TestDatabase::fresh('pgsql', 'a');
    $schema = new class extends PhemaSchema
    {
        public const string TEXT = 'a\\\'; create table injected (x integer); --';

        public function definition(): void
        {
            Schema::create('t', function (Blueprint $table) {
                $table->string('c')->default(self::TEXT)->comment(self::TEXT);
                $table->comment(self::TEXT);
            });
        }

        public function migrations(): array
        {
            return [];
        }
    };

    try {
        $connection = DB::connection($database->connection);
        $connection->statement('set standard_conforming_strings = off');
        app(Loader::class)->load($connection, $schema);
        $loaded = $connection->getSchemaBuilder();

        expect($loaded->hasTable('injected'))->toBeFalse()
            ->and($loaded->getColumns('t')[0]['comment'])->toBe($schema::TEXT)
            ->and($connection->scalar('show standard_conforming_strings'))->toBe('off');

        rescue(fn () => $connection->transaction(fn () => app(Loader::class)->load($connection, $schema)), report: false);

        expect($connection->scalar('show standard_conforming_strings'))->toBe('off');
    } finally {
        TestDatabase::dropAll([$database]);
    }
});
