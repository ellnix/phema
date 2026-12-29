<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Model\Database;
use Phema\Model\Problem;
use Phema\Model\Table;
use Phema\Read\SchemaReader;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\FakeInspector;
use Phema\Tests\Support\Make;
use Phema\Tests\Support\TestDatabase;

/**
 * @param  Closure(Connection): void  $test
 * @param  array<string, mixed>  $config
 */
function onFreshDatabase(string $engine, Closure $test, array $config = []): void
{
    $database = TestDatabase::fresh($engine);

    try {
        foreach ($config as $key => $value) {
            config(["database.connections.{$database->connection}.{$key}" => $value]);
        }

        DB::purge($database->connection);
        $test(DB::connection($database->connection));
    } finally {
        TestDatabase::dropAll([$database]);
    }
}

function tableNamed(Database $database, string $name): Table
{
    foreach ($database->tables as $table) {
        if ($table->name === $name) {
            return $table;
        }
    }

    throw new RuntimeException("No table [{$name}].");
}

/**
 * @return list<string>
 */
function tableNames(Database $database): array
{
    $names = array_map(fn (Table $table): string => $table->name, $database->tables);
    sort($names);

    return $names;
}

/**
 * @return list<string>
 */
function problemKeys(Database $database): array
{
    $keys = array_map(fn (Problem $problem): string => $problem->key(), $database->problems);
    sort($keys);

    return $keys;
}

function createMigrationsTable(Connection $connection, string $name = 'migrations'): void
{
    $connection->getSchemaBuilder()->create($name, function (Blueprint $table): void {
        $table->increments('id');
        $table->string('migration');
        $table->integer('batch');
    });
    $connection->table($name)->insert([
        ['migration' => '2024_01_02_000000_second', 'batch' => 1],
        ['migration' => '2023_01_01_000000_later', 'batch' => 2],
        ['migration' => '2024_01_01_000000_first', 'batch' => 1],
    ]);
}

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql');

foreach ($plan->run as $engine) {
    it("reads tables, columns, foreign keys and migrations on {$engine}", function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            $schema = Schema::connection($connection->getName());
            $schema->create('users', function (Blueprint $table): void {
                $table->bigIncrements('id');
            });
            $schema->create('posts', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('title', 100)->default('untitled');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            });
            createMigrationsTable($connection);
            $index = Make::index('posts_primary', ['id'], 'primary');

            $database = (new SchemaReader)->read($connection, new FakeInspector(indexes: ['posts' => [$index]]), 'migrations');

            $posts = tableNamed($database, 'posts');
            [$id, $userId, $title] = $posts->columns;
            [$key] = $posts->foreignKeys;

            expect(tableNames($database))->toBe(['posts', 'users'])
                ->and($database->migrations)->toEqualCanonicalizing([
                    '2023_01_01_000000_later', '2024_01_01_000000_first', '2024_01_02_000000_second',
                ])
                ->and($database->problems)->toBe([])
                ->and($database->unprefixedTables)->toBe(0)
                ->and($posts->indexes)->toBe([$index])
                ->and($posts->comment)->toBeNull()
                ->and($id->autoIncrement)->toBeTrue()
                ->and($userId->nullable)->toBeTrue()
                ->and($userId->autoIncrement)->toBeFalse()
                ->and($title->name)->toBe('title')
                ->and($title->nullable)->toBeFalse()
                ->and($title->type)->toContain('char')
                ->and($title->default)->toContain('untitled')
                ->and($key->columns)->toBe(['user_id'])
                ->and($key->table)->toBe('users')
                ->and($key->references)->toBe(['id'])
                ->and($key->onDelete)->toBe('cascade')
                // A MariaDB server says "restrict" for no action; correcting that is the inspector's job.
                ->and($key->onUpdate)->toBe($connection->getDriverName() === 'mariadb' ? 'restrict' : null);
        });
    });

    it("lets the inspector's facts replace what Laravel reports, also with null, on {$engine}", function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            $schema = Schema::connection($connection->getName());
            $schema->create('users', function (Blueprint $table): void {
                $table->integer('id')->primary();
            });
            $schema->create('posts', function (Blueprint $table): void {
                $table->integer('user_id')->default(5);
                $table->foreign('user_id', 'fk_user')->references('id')->on('users')->onDelete('cascade');
            });
            // SQLite keeps no names, so it has no facts about keys.
            $name = $connection->getDriverName() === 'sqlite' ? null : 'fk_user';
            $inspector = new FakeInspector(
                columnFacts: ['posts' => ['user_id' => [
                    'type' => 'json', 'default' => null, 'defaultIsExpression' => true, 'autoIncrement' => true,
                    'generated' => 'x', 'stored' => true, 'identity' => 'always', 'collation' => 'c', 'srid' => 4326,
                    'onUpdate' => 'now()', 'invisible' => true, 'enum' => ['a'],
                ]]],
                foreignKeyFacts: ['posts' => ['fk_user' => [
                    'onDelete' => null, 'onUpdate' => 'no action', 'deferrable' => 'deferred', 'notValid' => true,
                ]]],
                tableFacts: ['posts' => ['comment' => 'Fact', 'engine' => 'E', 'collation' => null]],
            );

            $posts = tableNamed((new SchemaReader)->read($connection, $inspector, 'migrations'), 'posts');

            expect($posts->columns[0])->toEqual(Make::column(
                'user_id', 'json', default: null, defaultIsExpression: true, autoIncrement: true, identity: 'always',
                collation: 'c', generated: 'x', stored: true, onUpdate: 'now()', invisible: true, srid: 4326, enum: ['a'],
            ))
                ->and([$posts->comment, $posts->engine, $posts->collation])->toBe(['Fact', 'E', null])
                ->and($posts->foreignKeys[0])->toEqual($name === null
                    ? Make::foreignKey(null, table: 'users', onDelete: 'cascade')
                    : Make::foreignKey($name, onUpdate: 'no action', deferrable: 'deferred', notValid: true));
        });
    });

    it("skips unprefixed tables and reports keys to them on {$engine}", function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            $name = (string) $connection->getName();
            $connection->statement('create table other (id integer primary key)');
            $connection->statement('create table outsider (id integer primary key)');
            $schema = Schema::connection($name);
            $schema->create('posts', function (Blueprint $table): void {
                $table->integer('other_id');
            });
            $connection->statement('create table app_comments (other_id integer, constraint fk_other foreign key (other_id) references other (id))');
            createMigrationsTable($connection);

            $database = (new SchemaReader)->read($connection, new FakeInspector(problems: [
                new Problem('index', 'migrations', 'x', 'x'),
                new Problem('table', null, 'migrations', 'x'),
                new Problem('view', null, 'migrations', 'x'),
                new Problem('index', 'posts', 'x', 'x'),
            ]), 'migrations');

            $key = $connection->getDriverName() === 'sqlite'
                ? 'foreign:comments.other_id>main.other.id'
                : 'foreign:comments.fk_other';

            expect(tableNames($database))->toBe(['comments', 'posts'])
                ->and($database->unprefixedTables)->toBe(2)
                ->and($database->migrations)->toHaveCount(3)
                ->and(tableNamed($database, 'comments')->foreignKeys)->toBe([])
                ->and(problemKeys($database))->toBe([$key, 'index:posts.x', 'view:migrations']);
        }, ['prefix' => 'app_']);
    });
}

foreach ($plan->skip as $engine => $reason) {
    it("reads a database on {$engine}")->skip($reason);
}

foreach (Engines::only('mysql', 'mariadb')->run as $engine) {
    it("reports a key into another database on {$engine}", function () use ($engine) {
        $other = TestDatabase::fresh($engine, 'b');

        try {
            onFreshDatabase($engine, function (Connection $connection) use ($other): void {
                $connection->statement("create table `{$other->name}`.users (id int primary key)");
                $connection->statement("create table posts (user_id int, constraint fk_far foreign key (user_id) references `{$other->name}`.users (id))");

                $database = (new SchemaReader)->read($connection, new FakeInspector, 'migrations');

                expect(tableNames($database))->toBe(['posts'])
                    ->and(tableNamed($database, 'posts')->foreignKeys)->toBe([])
                    ->and(problemKeys($database))->toBe(['foreign:posts.fk_far'])
                    ->and($database->unprefixedTables)->toBe(0);
            });
        } finally {
            TestDatabase::dropAll([$other]);
        }
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    it('reads the current schema and reports the rest of the search path', function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            $connection->statement('create schema app');
            $connection->statement('create schema extra');
            $connection->statement('create schema unsearched');
            $connection->statement('create table app.users (id int primary key)');
            $connection->statement('create table extra.things (id int primary key)');
            $connection->statement('create table extra.migrations (id int primary key)');
            $connection->statement('create table unsearched.hidden (id int)');
            $connection->statement('create table app.posts (user_id int, constraint fk_near foreign key (user_id) references app.users (id), constraint fk_far foreign key (user_id) references extra.things (id))');
            createMigrationsTable($connection);

            $database = (new SchemaReader)->read($connection, new FakeInspector, 'migrations');

            expect(tableNames($database))->toBe(['posts', 'users'])
                ->and($database->migrations)->toHaveCount(3)
                ->and(array_column(tableNamed($database, 'posts')->foreignKeys, 'name'))->toBe(['fk_near'])
                ->and(problemKeys($database))->toBe(['foreign:posts.fk_far', 'table:extra.migrations', 'table:extra.things']);
            // The first entry names no schema, which Laravel would still take as the current one.
        }, ['search_path' => '"$user", app, extra']);
    });

    it('stops when there is no current schema', function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            expect(fn () => (new SchemaReader)->read($connection, new FakeInspector, 'migrations'))
                ->toThrow(RuntimeException::class, 'no current schema');
        }, ['search_path' => 'nowhere']);
    });
}

it('takes the primary key where SQLite references a table without columns', function () {
    onFreshDatabase('sqlite', function (Connection $connection): void {
        $connection->statement('create table users (id integer primary key)');
        $connection->statement('create table bare (id integer)');
        $connection->statement('create table posts (user_id integer references users, a integer references bare, b integer references bare)');

        $inspector = new FakeInspector(indexes: ['users' => [Make::index('primary', ['id'], 'primary')]]);
        $database = (new SchemaReader)->read($connection, $inspector, 'migrations');

        expect(tableNamed($database, 'posts')->foreignKeys)->toEqual([Make::foreignKey(null)])
            ->and(problemKeys($database))->toBe(['foreign:posts.a>main.bare', 'foreign:posts.b>main.bare']);
    });
});

it('reports a generated column whose expression Laravel cannot read', function () {
    onFreshDatabase('sqlite', function (Connection $connection): void {
        $connection->statement('create table posts (a integer, b integer generated always as (abs(abs(abs(abs(a))))) virtual)');

        $database = (new SchemaReader)->read($connection, new FakeInspector, 'migrations');

        expect(problemKeys($database))->toBe(['column:posts.b'])
            ->and((new SchemaReader)->read($connection, new FakeInspector(columnFacts: ['posts' => ['b' => ['generated' => 'a']]]), 'migrations')->problems)->toBe([]);
    });
});

it('leaves columns of a table whose name Laravel would split unread', function () {
    onFreshDatabase('sqlite', function (Connection $connection): void {
        $connection->statement('create table "a.b.c" (id integer)');

        $database = (new SchemaReader)->read($connection, new FakeInspector, 'migrations');

        expect(tableNames($database))->toBe(['a.b.c'])
            ->and($database->tables[0]->columns)->toBe([])
            ->and($database->migrations)->toBe([]);
    });
});
