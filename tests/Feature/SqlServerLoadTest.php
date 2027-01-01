<?php

declare(strict_types=1);

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Grammar;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\PhemaSchema;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

/*
 * SQL Server needs no ";" between statements, so nothing but the parentheses
 * around an expression keeps it from saying more than a value.
 */

$plan = Engines::only('sqlsrv');

/** As DB::raw() makes one, from text that is no literal. */
function sqlServerRaw(string $sql): Expression
{
    return new readonly class($sql) implements Expression
    {
        public function __construct(private string $sql) {}

        public function getValue(Grammar $grammar): string
        {
            return $this->sql;
        }
    };
}

function sqlServerSchema(Closure $definition): PhemaSchema
{
    return new class($definition) extends PhemaSchema
    {
        public function __construct(private readonly Closure $definitions) {}

        public function definition(): void
        {
            ($this->definitions)();
        }

        public function migrations(): array
        {
            return ['2024_01_01_000000_créate_日本'];
        }
    };
}

/** Why table "t" was refused, or null. */
function sqlServerLoad(Connection $connection, Closure $columns): ?string
{
    try {
        app(Loader::class)->load($connection, sqlServerSchema(fn () => Schema::create('t', $columns)));
    } catch (LoadFailed $exception) {
        return $exception->getMessage();
    }

    return null;
}

/**
 * Everything an expression could add or take away.
 *
 * @return array{tables: list<string>, columns: list<string>, defaults: int, checks: int, indexes: int}
 */
function sqlServerShape(Connection $connection): array
{
    $count = function (string $from) use ($connection): int {
        $number = $connection->scalar("select count(*) from {$from}");

        return is_numeric($number) ? (int) $number : -1;
    };
    $names = fn (string $sql): array => array_values(array_filter(
        array_map(fn (mixed $row): mixed => is_object($row) ? (get_object_vars($row)['name'] ?? null) : null, $connection->select($sql)),
        is_string(...),
    ));

    return [
        'tables' => $names("select name from sys.tables where name <> 'migrations' order by name"),
        'columns' => $names("select name from sys.columns where object_id = object_id('t') order by column_id"),
        'defaults' => $count('sys.default_constraints'),
        'checks' => $count('sys.check_constraints'),
        'indexes' => $count("sys.indexes where object_id = object_id('t') and type > 0"),
    ];
}

/** @return array<mixed> */
function sqlServerSettings(Connection $connection): array
{
    $names = ['QUOTED_IDENTIFIER', 'ANSI_NULLS', 'ANSI_PADDING', 'ANSI_WARNINGS', 'CONCAT_NULL_YIELDS_NULL', 'NUMERIC_ROUNDABORT'];
    $selects = implode(', ', array_map(fn (string $name): string => "cast(sessionproperty('{$name}') as int) as {$name}", $names));

    return (array) $connection->selectOne("select {$selects}, @@options & 2 as implicit_transactions");
}

foreach ($plan->run as $engine) {
    // Each would add a column, a constraint or a statement if its parentheses did not hold.
    it("keeps a default and a computed column on {$engine} in their place", function (string $sql, string $as) {
        $database = TestDatabase::fresh('sqlsrv');

        try {
            $connection = DB::connection($database->connection);
            $connection->getSchemaBuilder()->create('p', fn (Blueprint $table) => $table->integer('k')->primary());
            $failure = sqlServerLoad($connection, function (Blueprint $table) use ($sql, $as) {
                $table->integer('z')->nullable();

                $as === 'default' ? $table->integer('a')->nullable()->default(sqlServerRaw($sql)) : $table->computed('a', $sql);
            });

            $expected = $failure === null
                ? ['tables' => ['p', 't'], 'columns' => ['z', 'a'], 'defaults' => $as === 'default' ? 1 : 0, 'checks' => 0, 'indexes' => 0]
                : ['tables' => ['p'], 'columns' => [], 'defaults' => 0, 'checks' => 0, 'indexes' => 0];

            expect(sqlServerShape($connection))->toBe($expected);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    })->with([
        'another column' => '1), evil int default (2',
        'a column without a comma' => '1) check (1 = 0',
        'a statement of its own' => '1) create table injected (a int) select (1',
        'a statement after the default' => '1 create table injected (a int)',
        'a drop' => '0)) drop table p --',
        'a ";"' => '1); drop table p; select (1',
        'a constraint' => '1 check (1 = 0)',
        'unique' => '1 unique',
        'references' => '1 references p (k)',
        'not null' => '1 not null',
        'a comment that takes the parenthesis' => '1 --',
        'an open comment' => '1 /* ',
        'a comment that does not nest elsewhere' => '1 /* /* */ ), evil int default (2 */',
        'a line comment that CR ends' => "1 --\r), evil int default (2",
        'money that is no comment' => "\$-- ), evil int default (2\n",
        'a bracket that is not one' => "[a]]), evil int default (2 --]\n",
        'an ODBC escape' => "{fn length(') , evil int default (2')}",
        'a continued quote' => "'a\\\n'), evil int default (2 --'",
    ])->with(['default', 'computed']);

    it("loads ordinary expressions on {$engine}", function (string $sql, string $value) {
        $database = TestDatabase::fresh('sqlsrv');

        try {
            $connection = DB::connection($database->connection);
            $failure = sqlServerLoad($connection, function (Blueprint $table) use ($sql) {
                $table->integer('k');
                $table->string('c', 40)->default(sqlServerRaw($sql));
                $table->computed('g', $sql);
            });

            expect($failure)->toBeNull();
            $connection->table('t')->insert(['k' => 1]);
            $row = (array) $connection->table('t')->first();

            expect($row['c'])->toBe($value)->and($row['g'])->toBe($value);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    })->with([
        'a ";" and a ")"' => ["'a;b)'", 'a;b)'],
        'a non-ASCII string with N' => ["upper(N'日本é')", '日本É'],
        'what PDO takes for parameters' => ["'? :x'", '? :x'],
        'the same after a nested comment' => ["/* /* */ */ ':x ?'", ':x ?'],
        'braces' => ["'{fn now()}'", '{fn now()}'],
        'a comment' => ['1 /* ) */', '1'],
    ]);

    it("refuses on {$engine} what a code page or a line break would change", function (Closure $columns, string $reason) {
        $database = TestDatabase::fresh('sqlsrv');

        try {
            $connection = DB::connection($database->connection);

            expect(sqlServerLoad($connection, $columns))->toContain($reason)
                ->and($connection->getSchemaBuilder()->hasTable('t'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    })->with([
        'a string without N in a default' => [fn (Blueprint $table) => $table->string('c')->default(DB::raw("upper('日本x')")), 'without N'],
        'a string without N in a computed column' => [fn (Blueprint $table) => $table->computed('c', "upper('日本x')"), 'without N'],
        'a plain default over two lines' => [fn (Blueprint $table) => $table->string('c')->default("a\\\nb"), 'line break'],
        'a plain default over two lines of CR' => [fn (Blueprint $table) => $table->string('c')->default("a\\\rb"), 'line break'],
        'an enum value over two lines' => [fn (Blueprint $table) => $table->enum('c', ["a\\\nb"]), 'between the quotes'],
        'an enum value with a quote' => [fn (Blueprint $table) => $table->enum('c', ["a'b"]), 'between the quotes'],
        'storedAs' => [fn (Blueprint $table) => $table->integer('c')->storedAs('1'), 'generated column [c]'],
        'virtualAs' => [fn (Blueprint $table) => $table->integer('c')->virtualAs('1'), 'generated column [c]'],
        'an enum name with a double quote' => [fn (Blueprint $table) => $table->enum('a"b', ['x']), 'double quote'],
    ]);

    // PDO does not know names in brackets: a quote in one makes it take what follows as
    // outside a string, and write "?" over ":x" without a word.
    it("sends {$engine} an expression that PDO would rewrite as it is", function () {
        $database = TestDatabase::fresh('sqlsrv');

        try {
            $connection = DB::connection($database->connection);
            $failure = sqlServerLoad($connection, function (Blueprint $table) {
                $table->string("a'")->nullable();
                $table->computed('b', "isnull([a'], ':x')");
            });
            $connection->table('t')->insert(["a'" => null]);

            expect($failure)->toBeNull()
                ->and($connection->table('t')->value('b'))->toBe(':x');
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });

    // The ODBC driver counts parameters itself and does not know that comments nest.
    // It fails, where PDO would have changed the string without a word.
    it("fails on {$engine} rather than change what the driver miscounts", function () {
        $database = TestDatabase::fresh('sqlsrv');

        try {
            $connection = DB::connection($database->connection);
            $failure = sqlServerLoad($connection, fn (Blueprint $table) => $table->string('c')->default(DB::raw("/* /* */ ' */ '?'")));

            expect($failure)->toContain('COUNT field')
                ->and($connection->getSchemaBuilder()->hasTable('t'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });

    // The database's code page has no such characters, so only N keeps them.
    it("loads the characters of plain defaults, enum values and migrations on {$engine}", function () {
        $database = TestDatabase::fresh('sqlsrv');

        try {
            $connection = DB::connection($database->connection);
            $connection->getSchemaBuilder()->create('migrations', function (Blueprint $table) {
                $table->increments('id');
                $table->string('migration');
                $table->integer('batch');
            });
            $failure = sqlServerLoad($connection, function (Blueprint $table) {
                $table->integer('k');
                $table->string('c')->default("日本 'é'");
                $table->enum('e', ['a', 'ö日'])->default('ö日');
            });
            $connection->table('t')->insert(['k' => 1]);

            expect($failure)->toBeNull()
                ->and((array) $connection->table('t')->first())->toBe(['k' => '1', 'c' => "日本 'é'", 'e' => 'ö日'])
                ->and($connection->table('migrations')->value('migration'))->toBe('2024_01_01_000000_créate_日本');
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });

    it("writes \"restrict\" as \"no action\" on {$engine}", function () {
        $database = TestDatabase::fresh('sqlsrv');

        try {
            $connection = DB::connection($database->connection);
            app(Loader::class)->load($connection, sqlServerSchema(function () {
                Schema::create('p', fn (Blueprint $table) => $table->integer('k')->primary());
                Schema::create('t', function (Blueprint $table) {
                    $table->integer('k');
                    $table->foreign('k')->references('k')->on('p')->restrictOnDelete()->onUpdate('RESTRICT');
                });
            }));
            $key = $connection->selectOne('select delete_referential_action_desc as d, update_referential_action_desc as u from sys.foreign_keys');

            expect((array) $key)->toBe(['d' => 'NO_ACTION', 'u' => 'NO_ACTION']);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });

    // A rollback does not undo a SET, so a failed load has to.
    it("loads under its own settings on {$engine} and gives the session back as it was", function (string $set, bool $fails) {
        $database = TestDatabase::fresh('sqlsrv');

        try {
            $connection = DB::connection($database->connection);
            $connection->getPdo()->exec("set {$set}");
            $before = sqlServerSettings($connection);
            $failure = sqlServerLoad($connection, function (Blueprint $table) use ($fails) {
                $table->integer('a');
                $table->computed('b', 'a + 1')->persisted();
                $table->index('b');
                $table->enum('e', ['x']);

                if ($fails) {
                    $table->computed('c', 'missing + 1');
                }
            });

            expect($failure === null)->toBe(! $fails, (string) $failure)
                ->and(sqlServerSettings($connection))->toBe($before)
                ->and($connection->transactionLevel())->toBe(0)
                ->and($connection->scalar('select @@trancount'))->toBe('0');

            if (! $fails) {
                // What ANSI_PADDING off would have left on the table for good.
                expect($connection->scalar("select count(*) from sys.columns where object_id = object_id('t') and is_ansi_padded = 0 and system_type_id = 231"))->toBe('0');
            }
        } finally {
            TestDatabase::dropAll([$database]);
        }
    })->with([
        'quoted_identifier off', 'ansi_nulls off', 'ansi_padding off', 'ansi_warnings off',
        'concat_null_yields_null off', 'numeric_roundabort on', 'implicit_transactions on',
    ])->with(['succeeding' => false, 'failing' => true]);

    it("reads the settings of the session it writes through on {$engine}", function () {
        $database = TestDatabase::fresh('sqlsrv', 'a', ['read' => ['host' => '127.0.0.1'], 'write' => ['host' => '127.0.0.1']]);

        try {
            $connection = DB::connection($database->connection);
            $connection->getPdo()->exec('set numeric_roundabort on');
            $failure = sqlServerLoad($connection, function (Blueprint $table) {
                $table->decimal('a');
                $table->computed('b', 'a * 2')->persisted();
            });

            expect($failure)->toBeNull();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });

    // The grammar writes a default bare, and here nothing but parentheses ends one.
    it("writes every default in parentheses on {$engine}", function () {
        $database = TestDatabase::fresh('sqlsrv');

        try {
            $connection = DB::connection($database->connection);
            $statements = [];
            $connection->listen(function (QueryExecuted $query) use (&$statements) {
                $statements[] = $query->sql;
            });
            sqlServerLoad($connection, function (Blueprint $table) {
                $table->string('a')->default(sqlServerRaw("'x'"));
                $table->dateTime('b')->useCurrent();
                $table->integer('c')->default(sqlServerRaw('-1'));
            });

            expect(implode("\n", $statements))->toContain("default ('x')", 'default (-1)');
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });

    it("binds what it records on {$engine} whatever PDO is told, and gives the attributes back", function (int $attribute, int|bool $value) {
        $database = TestDatabase::fresh('sqlsrv', 'a', ['options' => [$attribute => $value]]);

        try {
            $connection = DB::connection($database->connection);
            $connection->getSchemaBuilder()->create('migrations', function (Blueprint $table) {
                $table->increments('id');
                $table->string('migration');
                $table->integer('batch');
            });
            $failure = sqlServerLoad($connection, fn (Blueprint $table) => $table->integer('k'));

            expect($failure)->toBeNull()
                ->and($connection->getPdo()->getAttribute($attribute))->toBe($value);

            $connection->getPdo()->setAttribute($attribute, $attribute === PDO::ATTR_EMULATE_PREPARES ? false : 65001);

            expect($connection->table('migrations')->value('migration'))->toBe('2024_01_01_000000_créate_日本');
        } finally {
            TestDatabase::dropAll([$database]);
        }
    })->with([
        // Closures, as the second is a constant of the driver.
        'emulated prepares' => fn () => [PDO::ATTR_EMULATE_PREPARES, true],
        'the system encoding' => fn () => [PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_SYSTEM],
    ]);

    it("refuses in a dry run on {$engine} what a load would", function () {
        $database = TestDatabase::fresh('sqlsrv');

        try {
            $schema = sqlServerSchema(fn () => Schema::create('t', fn (Blueprint $table) => $table->computed('c', '1) create table injected (a int) select (1')));

            expect(fn () => app(Loader::class)->dryRun(DB::connection($database->connection), $schema))->toThrow(LoadFailed::class);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach ($plan->skip as $engine => $reason) {
    it("loads safely into {$engine}")->skip($reason);
}
