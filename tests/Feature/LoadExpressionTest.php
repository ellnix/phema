<?php

declare(strict_types=1);

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use Illuminate\Database\Grammar;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Dump\Dumper;
use Phema\Dump\DumpFailed;
use Phema\Dump\SchemaFile;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\PhemaSchema;
use Phema\SqlText;
use Phema\Tests\Support\Ddl;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

/*
 * Expressions are copied from one database into the statements of another,
 * which may read them differently. A load is either refused, or makes exactly
 * the columns of the file: never fewer, never another table or constraint.
 */
$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');

/**
 * DDL whose expressions some engine splits in another place, by the engine that takes it.
 *
 * @return array<string, array{string, string}>
 */
function crafted(): array
{
    $sqlite = [
        'a default that closes the column list' => "a text default ('\\' || ')) -- '), z int not null, y int",
        'the same with "#"' => "a text default ('\\' || ')) # '), z int not null, y int",
        'a generated column that becomes a select' => "g text generated always as ('\\' || ')) select 7 as z -- ') stored, k int",
        'a comment the server runs' => 'a int default (1 /*!), extra int default (2 */), y int',
        'a comment only MariaDB runs' => 'a int default (1 /*M!), extra int default (2 */), y int',
        'a name that ends in a backslash' => '"a\\" int, g text generated always as ("a\\" || \' ")) -- \') stored, y int',
        'a check of its own' => "z int, a text default ('\\' || ') check (1 = 0 and \"' || 1 /*\" <> 'q' /* */), y int",
    ];
    $maria = [
        'a quote after a backslash' => "a varchar(99) default (concat('\\'',')) -- ')), z int not null",
        'a double quoted string' => "a varchar(50) default (concat(\"'\",\" )) -- \")), y int",
        'a generated column that loses the next' => "g varchar(99) generated always as (concat('\\'',')) stored) -- ')) stored, y int",
        'a generated column with a ";"' => "c varchar(50) as (concat('\\'',' ))); -- ')) stored, z int",
    ];

    return [
        ...array_map(fn (string $columns): array => ['sqlite', $columns], $sqlite),
        ...array_map(fn (string $columns): array => ['mariadb', $columns], $maria),
        ...array_combine(
            array_map(fn (string $name): string => "{$name}, from MySQL", array_keys(array_slice($maria, 0, 2))),
            array_map(fn (string $columns): array => ['mysql', str_replace('default (', 'default (', $columns)], array_slice($maria, 0, 2)),
        ),
    ];
}

/**
 * Everything about table "t" that an expression could add or take away.
 *
 * @return array{columns: list<string>, required: array<int, string>, constraints: int, tables: list<string>}
 */
function shape(Connection $connection): array
{
    $schema = $connection->getSchemaBuilder();
    $columns = $schema->getColumns('t');
    $constraints = count($schema->getForeignKeys('t')) + count($schema->getIndexes('t'));
    $sql = match ($connection->getDriverName()) {
        'mysql', 'mariadb' => "select count(*) from information_schema.check_constraints where constraint_schema = database() and check_clause not like 'json_valid%'",
        'pgsql' => "select count(*) from pg_constraint where conrelid = 't'::regclass and contype <> 'n'",
        'sqlsrv' => "select count(*) from sys.check_constraints where parent_object_id = object_id('t')",
        default => null,
    };
    // SQLite lists no checks, so they are counted as words of the definition, outside its strings.
    $definition = $sql === null ? $connection->table('sqlite_master')->where('name', 't')->value('sql') : null;
    $checks = $sql !== null ? $connection->scalar($sql) : count(array_filter(
        SqlText::tokens(is_string($definition) ? $definition : '', 'sqlite'),
        fn (array $token): bool => strcasecmp($token['text'], 'check') === 0,
    ));

    return [
        'columns' => array_column($columns, 'name'),
        // PostgreSQL makes a generated column "not null" unless the file says nullable(), whatever the source had.
        'required' => array_column(array_filter($columns, fn (array $column): bool => ! $column['nullable'] && $column['generation'] === null), 'name'),
        'constraints' => $constraints + (is_numeric($checks) ? (int) $checks : 0),
        'tables' => array_values(array_diff(array_column($schema->getTables($schema->getCurrentSchemaName()), 'name'), ['migrations'])),
    ];
}

/**
 * @return array<string, mixed>
 */
function settings(bool $emulated): array
{
    return $emulated ? ['options' => [PDO::ATTR_EMULATE_PREPARES => true]] : [];
}

foreach (array_intersect(['sqlite', 'mysql', 'mariadb'], $plan->run) as $source) {
    foreach ($plan->run as $target) {
        it("loads all of a table dumped from {$source} into {$target}, or refuses it", function (string $columns, bool $emulated) use ($source, $target) {
            $databases = [];
            $path = sys_get_temp_dir().'/'.Engines::databaseName('a').'.expression.php';

            try {
                $a = $databases[] = TestDatabase::fresh($source, 'a');
                $b = $databases[] = TestDatabase::fresh($target, 'b', settings($emulated));
                config(['phema.schema_file' => $path, 'phema.dumps_enabled' => true]);

                Ddl::run(DB::connection($a->connection), "create table t ({$columns})");
                $before = shape(DB::connection($a->connection));

                try {
                    app(Dumper::class)->dump(DB::connection($a->connection));
                    app(Loader::class)->load(DB::connection($b->connection), app(SchemaFile::class)->load());
                } catch (DumpFailed|LoadFailed) {
                    expect(DB::connection($b->connection)->getSchemaBuilder()->hasTable('injected'))->toBeFalse();

                    return;
                }

                expect(shape(DB::connection($b->connection)))->toBe($before);
            } finally {
                if (is_file($path)) {
                    unlink($path);
                }

                TestDatabase::dropAll($databases);
            }
        })->with(array_map(
            fn (array $case): array => [$case[1]],
            array_filter(crafted(), fn (array $case): bool => $case[0] === $source),
        ))->with(['native prepares' => false, 'emulated prepares' => true]);
    }
}

/**
 * As DB::raw() makes one, from text that is no literal.
 */
function expression(string $sql): Expression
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

/**
 * Loads one table and returns why it was refused, or null.
 */
function expressionLoad(Connection $connection, Closure $columns): ?string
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
        app(Loader::class)->load($connection, $schema);
    } catch (LoadFailed $exception) {
        return $exception->getMessage();
    }

    return null;
}

foreach ($plan->run as $engine) {
    // Balanced, and yet more than a value: only parentheses keep a default from saying these.
    it("never lets a default constrain its column on {$engine}", function (string $default, bool $emulated) use ($engine) {
        $database = TestDatabase::fresh($engine, 'a', settings($emulated));

        try {
            $connection = DB::connection($database->connection);
            $connection->getSchemaBuilder()->create('p', fn (Blueprint $table) => $table->string('k', 20)->primary());
            $failure = expressionLoad($connection, function (Blueprint $table) use ($default) {
                $table->integer('z')->nullable();
                $table->string('a', 20)->nullable()->default(expression($default));
            });

            if ($failure !== null) {
                expect($connection->getSchemaBuilder()->hasTable('t'))->toBeFalse();

                return;
            }

            expect(shape($connection))->toBe(['columns' => ['z', 'a'], 'required' => [], 'constraints' => 0, 'tables' => ['p', 't']]);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    })->with([
        'unique' => "lower('x') unique",
        'check' => "lower('x') check (1 = 0)",
        'a check after a group' => "(lower('x')) check (1 = 0)",
        'references' => "lower('x') references p (k)",
        'collate' => "'a' collate utf8mb4_bin",
        'not null' => "lower('x') not null",
        'a comment that DEL starts' => "1 --\x7F ((\n) check (z = 0)) --\x7F",
        'a check split elsewhere' => "('\\' || ') check (1 = 0 and \"' || 1 /*\" <> 'q' /* */)",
    ])->with(['native prepares' => false, 'emulated prepares' => true]);

    it("loads ordinary expressions on {$engine}", function (string $default, string $value, bool $emulated) use ($engine) {
        // "--1" is a comment everywhere but on MySQL and MariaDB, which want a space after the dashes.
        if (str_contains($default, '--1') && in_array($engine, ['sqlite', 'pgsql', 'sqlsrv'], true)) {
            $value = '5';
        }

        $database = TestDatabase::fresh($engine, 'a', settings($emulated));

        try {
            $connection = DB::connection($database->connection);
            $failure = expressionLoad($connection, function (Blueprint $table) use ($default) {
                $table->integer('k');
                $table->string('c', 40)->default(expression($default));
            });
            $unprepared = $emulated && ! in_array($engine, ['sqlite', 'sqlsrv'], true) && str_contains($default, ';');

            if ($unprepared) {
                expect($failure)->toContain('[c]', '";"');

                return;
            }

            $connection->table('t')->insert(['k' => 1]);

            expect($failure)->toBeNull()
                ->and($connection->table('t')->value('c'))->toEqual($value);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    })->with([
        'a ";"' => ["('a;b')", 'a;b'],
        'a ","' => ["('a,b')", 'a,b'],
        'a ")"' => ["('a)b')", 'a)b'],
        'dashes' => ["('a -- b')", 'a -- b'],
        'a doubled quote' => ["('it''s')", "it's"],
        'comment marks' => ["('/*! x */ #')", '/*! x */ #'],
        'a comment' => ['(1 /* note */)', '1'],
        'dashes that subtract' => ["(5--1\n)", '6'],
        'a call' => ["lower('A,B')", 'a,b'],
        'a bare literal' => ["'x'", 'x'],
    ])->with(['native prepares' => false, 'emulated prepares' => true]);

    it("loads enum values that hold a \";\" or a \"?\" on {$engine}", function (bool $emulated) use ($engine) {
        $database = TestDatabase::fresh($engine, 'a', settings($emulated));

        try {
            $connection = DB::connection($database->connection);
            $failure = expressionLoad($connection, function (Blueprint $table) {
                $table->enum('c', ['a;b', 'c?d', "e''f"])->default("e'f");
                $table->integer('k')->nullable();
            });
            $connection->table('t')->insert(['k' => 1]);

            expect($failure)->toBeNull()
                ->and($connection->table('t')->value('c'))->toBe("e'f");
        } finally {
            TestDatabase::dropAll([$database]);
        }
    })->with(['native prepares' => false, 'emulated prepares' => true]);

    it("refuses a first counter value that is no number on {$engine}", function () use ($engine) {
        $database = TestDatabase::fresh($engine, 'a');

        try {
            $connection = DB::connection($database->connection);
            $failure = expressionLoad($connection, function (Blueprint $table) {
                $table->integer('k', true)->set('from', '5, comment = 1');
            });

            expect($failure)->toContain('not a number')
                ->and($connection->getSchemaBuilder()->hasTable('t'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });

    it("accepts no other ON UPDATE than the current time on {$engine}", function () use ($engine) {
        $database = TestDatabase::fresh($engine, 'a');

        try {
            $connection = DB::connection($database->connection);
            $failure = expressionLoad($connection, function (Blueprint $table) {
                $table->integer('k');
                $table->dateTime('c')->nullable()->onUpdate(DB::raw('current_timestamp, extra int'));
            });

            expect($failure)->toContain('[c]', 'CURRENT_TIMESTAMP')
                ->and($connection->getSchemaBuilder()->hasTable('t'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (array_intersect(['pgsql'], $plan->run) as $engine) {
    // How PostgreSQL prints an array, with commas that no parenthesis holds.
    it("loads an array default on {$engine}", function () use ($engine) {
        $database = TestDatabase::fresh($engine, 'a');

        try {
            $connection = DB::connection($database->connection);
            $failure = expressionLoad($connection, function (Blueprint $table) {
                $table->integer('k');
                $table->string('c', 40)->default(expression("array_to_string(ARRAY['a'::text, 'b'::text], ',')"));
            });
            $connection->table('t')->insert(['k' => 1]);

            expect($failure)->toBeNull()
                ->and($connection->table('t')->value('c'))->toBe('a,b');
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach ($plan->skip as $engine => $reason) {
    it("keeps expressions in their place on {$engine}")->skip($reason);
}
