<?php

declare(strict_types=1);

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use Illuminate\Database\Grammar;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\HtmlString;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\PhemaSchema;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

/*
 * A dump never writes change(), but a file edited by hand can. A changed column
 * and a value given as an object are held to what a new column with a plain
 * value is held to.
 */

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');

enum ChangedDefault: string
{
    case Path = 'a\\b';
}

/** As DB::raw() makes one, from text that is no literal. */
function changedRaw(string $sql): Expression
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

/** Loads a file with this definition() and returns why it was refused, or null. */
function changedLoad(Connection $connection, Closure $definition): ?string
{
    $schema = new class($definition) extends PhemaSchema
    {
        public function __construct(private readonly Closure $definitions) {}

        public function definition(): void
        {
            ($this->definitions)();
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

/**
 * Runs the test with table "t" of columns "k" and "a".
 *
 * @param  Closure(Connection): void  $test
 */
function withChangeable(string $engine, Closure $test): void
{
    $database = TestDatabase::fresh($engine);

    try {
        $connection = DB::connection($database->connection);
        $connection->getSchemaBuilder()->create('t', function (Blueprint $table) {
            $table->integer('k');
            $table->string('a', 60)->nullable();
        });
        $test($connection);
    } finally {
        TestDatabase::dropAll([$database]);
    }
}

/**
 * @return array{list<string>, bool} The columns of "t", and whether an expression made a table.
 */
function changedShape(Connection $connection): array
{
    $schema = $connection->getSchemaBuilder();

    return [array_column($schema->getColumns('t'), 'name'), $schema->hasTable('evil')];
}

/**
 * Says more than a default where it is written after "set default".
 */
function leavingDefaults(string $engine): string
{
    // SQL Server needs no "," or ";" to begin another statement, so only parentheses stop this one.
    return $engine === 'sqlsrv'
        ? "'1' for [a] create table evil (i int) alter table [t] add default '2'"
        : "'1', add column evil int";
}

foreach ($plan->run as $engine) {
    it("keeps a raw default of a changed column in its place on {$engine}", function (string $default) use ($engine) {
        withChangeable($engine, function (Connection $connection) use ($default) {
            $failure = changedLoad($connection, fn () => Schema::table('t', function (Blueprint $table) use ($default) {
                $table->string('a', 60)->nullable()->default(changedRaw($default))->change();
            }));

            expect($failure)->not->toBeNull()
                ->and(changedShape($connection))->toBe([['k', 'a'], false]);
        });
    })->with([
        'more than a default' => leavingDefaults($engine),
        'a comment that takes the rest' => "'1' --",
        'one parenthesis too many' => "'1') --",
    ]);

    // The other parts of a column that are written as they are. PostgreSQL's grammar and the
    // loader for SQL Server refuse a changed generated column whatever it holds.
    it("checks the rest of a changed column like a new one on {$engine}", function (Closure $change, string $part) use ($engine) {
        withChangeable($engine, function (Connection $connection) use ($change, $part) {
            $failure = changedLoad($connection, fn () => Schema::table('t', $change));

            expect($failure)->toContain($part)
                ->and(changedShape($connection))->toBe([['k', 'a'], false]);
        });
    })->with([
        'a generated expression' => [fn (Blueprint $table) => $table->integer('k')->storedAs('1) stored, add column evil int default (2')->change(), in_array($engine, ['pgsql', 'sqlsrv'], true) ? 'generated column' : '[k] (storedAs)'],
        'a virtual one' => [fn (Blueprint $table) => $table->integer('k')->virtualAs('1), add column evil int as (2')->change(), $engine === 'pgsql' ? 'generated column' : '[k]'],
        'a collation' => [fn (Blueprint $table) => $table->string('a', 60)->collation('x, add column evil int')->change(), '[a] (collation)'],
    ]);

    it("loads the defaults of changed and new columns as they are given on {$engine}", function (Closure $given, string $stored, bool $change) use ($engine) {
        withChangeable($engine, function (Connection $connection) use ($given, $stored, $change) {
            $column = $change ? 'a' : 'b';
            $failure = changedLoad($connection, fn () => Schema::table('t', function (Blueprint $table) use ($given, $column, $change) {
                $definition = $table->string($column, 60)->nullable()->default($given());

                if ($change) {
                    $definition->change();
                }
            }));

            expect($failure)->toBeNull();
            $connection->table('t')->insert(['k' => 1]);

            expect($connection->table('t')->value($column))->toBe($stored);
        });
    })->with([
        'non-ASCII' => [fn () => '日本 é', '日本 é'],
        'a backslash' => [fn () => "a\\b\\'c", "a\\b\\'c"],
        'an object with non-ASCII' => [fn () => str('日本 é'), '日本 é'],
        'an HtmlString' => [fn () => new HtmlString('日本 a\\b'), '日本 a\\b'],
        'an enum with a backslash' => [fn () => ChangedDefault::Path, 'a\\b'],
        'an expression' => [fn () => changedRaw("lower('A')"), 'a'],
    ])->with(['changed' => true, 'new' => false]);

    it("checks what is given as an object like a string on {$engine}", function (Closure $columns) use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $connection = DB::connection($database->connection);

            expect(changedLoad($connection, fn () => Schema::create('t', $columns)))->not->toBeNull()
                ->and($connection->getSchemaBuilder()->hasTable('t'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    })->with([
        'an enum value' => [fn (Blueprint $table) => $table->enum('e', [str("a') , evil int default ('")])],
        'an expression' => [$engine === 'sqlsrv'
            ? fn (Blueprint $table) => $table->computed('g', '1')->set('expression', str('1), evil as (2'))
            : fn (Blueprint $table) => $table->integer('g')->storedAs('1')->set('storedAs', str('1) stored, evil int default (2'))],
    ]);
}

if (in_array('pgsql', $plan->run, true)) {
    it('keeps what a changed column is converted with in its place on pgsql', function () {
        withChangeable('pgsql', function (Connection $connection) {
            $failure = changedLoad($connection, fn () => Schema::table('t', function (Blueprint $table) {
                $table->string('a', 60)->nullable()->change()->using('a, add column evil int');
            }));

            expect($failure)->toContain('[a] (using)')
                ->and(changedShape($connection))->toBe([['k', 'a'], false]);
        });
    });
}

foreach (array_intersect(['mysql', 'mariadb'], $plan->run) as $engine) {
    it("escapes a table comment given as an object on {$engine}", function () use ($engine) {
        withChangeable($engine, function (Connection $connection) {
            $comment = "x\\', add column evil int -- ";
            $failure = changedLoad($connection, fn () => Schema::table('t', fn (Blueprint $table) => $table->comment('')->set('comment', str($comment))));
            $stored = collect($connection->getSchemaBuilder()->getTables($connection->getDatabaseName()))->firstWhere('name', 't')['comment'] ?? null;

            expect($failure)->toBeNull()
                ->and($stored)->toBe($comment)
                ->and(changedShape($connection))->toBe([['k', 'a'], false]);
        });
    });
}

foreach ($plan->skip as $engine => $reason) {
    it("loads changed columns safely into {$engine}")->skip($reason);
}
