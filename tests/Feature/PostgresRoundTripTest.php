<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Phema\Dump\SchemaFile;
use Phema\Load\Loader;
use Phema\Read\PostgresInspector;
use Phema\SessionSettings;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\Postgres;
use Phema\Tests\Support\RoundTrip;

$plan = Engines::only('pgsql');

foreach ($plan->skip as $reason) {
    test('PostgreSQL round trips')->skip($reason);
}

if ($plan->run === []) {
    return;
}

afterEach(function () {
    Postgres::dropAll();
});

/**
 * @param  array{snapshots: array{array<array-key, mixed>, array<array-key, mixed>}, files: array{string, string}}  $result
 */
function postgresExpectSame(array $result): void
{
    expect($result['snapshots'][1])->toBe($result['snapshots'][0])
        ->and($result['files'][1])->toBe($result['files'][0]);
}

// Renaming leaves the names of sequences, primary keys and checks behind.
it('round-trips tables that Laravel altered', function () {
    $result = RoundTrip::of('pgsql', function (string $connection): void {
        $schema = Schema::connection($connection);
        $schema->create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->default("O'Brien");
            $table->enum('state', ['on', 'off']);
        });
        $schema->create('posts', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->integer('views')->default(0);
            $table->timestamp('seen_at')->useCurrent();
            $table->string('slug')->nullable()->unique();
            $table->fullText(['title', 'slug']);
        });
        $schema->table('posts', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body')->nullable();
        });
        $schema->table('posts', function (Blueprint $table): void {
            $table->string('title', 100)->default('untitled')->change();
            $table->renameColumn('body', 'content');
        });
        $schema->table('users', function (Blueprint $table): void {
            $table->renameColumn('state', 'status');
        });
        $schema->rename('users', 'people');
    });

    postgresExpectSame($result);
});

it('round-trips under a table prefix', function (bool $prefixIndexes) {
    $result = RoundTrip::of(
        'pgsql',
        'create table app_users (id bigserial primary key, email varchar(255) not null unique);'
        .'create table app_posts (user_id bigint not null references app_users (id))',
        ['prefix' => 'app_', 'prefix_indexes' => $prefixIndexes],
    );

    expect($result['files'][0])->toContain("Schema::create('users'");
    postgresExpectSame($result);
})->with([true, false]);

it('works in the server\'s current schema when the search path starts with one that does not exist', function () {
    $result = RoundTrip::of('pgsql', 'create table t (id serial primary key)', ['search_path' => 'missing,public']);

    expect($result['files'][0])->toContain("\$table->increments('id');");
    postgresExpectSame($result);
});

it('writes PostGIS types alike when the extension has a schema of its own', function () {
    $result = RoundTrip::of(
        'pgsql',
        'create schema extensions; create extension postgis schema extensions;'
        .' create table t (p geography(Point,4326), g geometry(Point,4326))',
        ['search_path' => 'public,extensions'],
    );

    // The loader creates the extension where it creates tables, so only the files can be compared.
    expect($result['files'][0])->toContain("->geography('p', 'point', 4326)", "->geometry('g', 'point', 4326)")
        ->and($result['files'][1])->toBe($result['files'][0]);
});

it('leaves pg_catalog out when the search path names it', function () {
    $result = RoundTrip::of('pgsql', 'create table t (a integer)', ['search_path' => 'public,pg_catalog']);

    expect($result['files'][0])->toContain("->integer('a')");
    postgresExpectSame($result);
});

// PostgreSQL quotes every name it prints in an expression, so what it stores stays in its place. A
// collation name is what the loader can refuse, once the collation itself is ignored.
it('names a column that PostgreSQL stores but loading would refuse', function () {
    config(['phema.ignore' => ['collation:my coll']]);

    expect(RoundTrip::problems('pgsql', 'create collation "my coll" (locale = \'C\'); create table t (a text collate "my coll")'))
        ->toBe(['column:t.a']);
});

it('never mixes tables of the same name from two schemas', function () {
    $ddl = 'create table t (mine integer); create schema other; create table other.t (theirs text, id serial primary key)';
    $result = RoundTrip::of('pgsql', $ddl);

    expect($result['files'][0])->toContain("->integer('mine')")
        ->and(str_contains($result['files'][0], 'theirs'))->toBeFalse()
        ->and(RoundTrip::problems('pgsql', $ddl, ['search_path' => 'public,other']))->toBe(['table:other.t']);
});

it('leaves out what is ignored and keeps the rest', function () {
    config(['phema.ignore' => ['view:*', 'index:t.partial', 'option:t.a.storage', 'check:t.positive']]);

    $result = RoundTrip::of('pgsql', 'create table t (a text, b integer constraint positive check (b > 0));'
        .'create index partial on t (b) where b > 1; create view v as select a from t;'
        .'alter table t alter a set storage external');

    expect($result['files'][0])->toContain("->text('a')")
        ->and(str_contains($result['files'][0], 'partial'))->toBeFalse()
        ->and($result['files'][1])->toBe($result['files'][0]);
});

it('round-trips what newer servers add', function () {
    $version = Postgres::version();
    $ddl = 'create table t (a integer, b integer);';
    $ddl .= $version >= 15 ? 'create unique index u on t (a) nulls not distinct; alter table t add constraint w unique nulls not distinct (b);' : '';
    $ddl .= $version >= 18 ? 'alter table t add column c integer generated always as (a + 1) virtual;' : '';

    $result = RoundTrip::of('pgsql', $ddl);

    expect(substr_count($result['files'][0], '->nullsNotDistinct()'))->toBe($version >= 15 ? 2 : 0)
        ->and(str_contains($result['files'][0], '->virtualAs('))->toBe($version >= 18);
    postgresExpectSame($result);
});

it('writes and loads UTF-8 over a connection that speaks latin1', function () {
    $result = RoundTrip::of('pgsql', function (string $connection): void {
        // The DDL is UTF-8 while the connection speaks latin1, like the config of the application. The
        // server converts a whole query string at once, so the encoding changes in calls of their own.
        $pdo = Postgres::connectionNamed($connection)->getPdo();
        $pdo->exec("set client_encoding = 'UTF8'");
        $pdo->exec('create table "Zürich" ("größe" integer, name text default \'Łódź\');'
            .' comment on table "Zürich" is \'é — 東京\';'
            .' comment on column "Zürich"."größe" is \'ö\'');
        $pdo->exec("set client_encoding = 'LATIN1'");
    }, ['charset' => 'latin1']);

    expect($result['files'][0])->toContain('Zürich', 'größe', 'Łódź', 'é — 東京')
        ->and(mb_check_encoding($result['files'][0], 'UTF-8'))->toBeTrue();
    postgresExpectSame($result);
});

it('gives the connection its own settings back, also after an error', function () {
    $database = Postgres::database('select 1');
    $connection = Postgres::connection($database);
    $connection->statement("set client_encoding = 'LATIN1'");
    $connection->statement('set quote_all_identifiers = on');
    $settings = fn (): array => [$connection->scalar('show client_encoding'), $connection->scalar('show quote_all_identifiers')];

    SessionSettings::reading($connection, fn () => expect($settings())->toBe(['UTF8', 'off']));
    expect($settings())->toBe(['LATIN1', 'on']);

    expect(fn () => SessionSettings::loading($connection, fn () => throw new RuntimeException('halfway')))->toThrow(RuntimeException::class, 'halfway')
        ->and($settings())->toBe(['LATIN1', 'on']);

    // Inside a caller's transaction, which goes on.
    $connection->transaction(function () use ($connection, $settings) {
        SessionSettings::reading($connection, fn () => null);
        expect($settings())->toBe(['LATIN1', 'on']);

        rescue(fn () => SessionSettings::reading($connection, fn () => $connection->select('select nothing')), report: false);
        expect($settings())->toBe(['LATIN1', 'on']);
    });
});

it('writes the same file whatever the session and the database are set to', function () {
    $ddl = (string) file_get_contents(dirname(__DIR__).'/Fixtures/pgsql/literals.sql');
    $plain = RoundTrip::of('pgsql', $ddl);

    $configured = RoundTrip::of('pgsql', function (string $connection) use ($ddl): void {
        $database = Postgres::connectionNamed($connection);
        $database->getPdo()->exec($ddl);

        foreach ([
            "datestyle = 'German'", "intervalstyle = 'sql_standard'", "timezone = 'Asia/Tokyo'", 'extra_float_digits = 0',
            'standard_conforming_strings = off', "bytea_output = 'escape'", "client_encoding = 'LATIN9'",
            'quote_all_identifiers = on',
        ] as $setting) {
            $database->getPdo()->exec("alter database {$database->getDatabaseName()} set {$setting}");
        }

        Postgres::reconnect($connection);
    });

    expect($configured['files'][0])->toBe($plain['files'][0]);
});

/**
 * What a database does with each statement: the rows it then holds, or the class of error.
 *
 * @param  list<string>  $statements
 * @return list<string>
 */
function postgresBehaviour(string $connection, array $statements): array
{
    $database = Postgres::connectionNamed($connection);
    $observed = [];

    foreach ($statements as $statement) {
        try {
            $rows = $database->select($statement);
            $observed[] = json_encode($rows, JSON_THROW_ON_ERROR);
        } catch (QueryException $exception) {
            $observed[] = "error {$exception->getCode()}";
        }
    }

    return $observed;
}

it('leaves a loaded database behaving like its source', function () {
    $ddl = 'create table users (id bigserial primary key, email varchar(10) not null unique, '
        ."role varchar(255) not null default 'member' check (role in ('admin', 'member')), "
        .'price numeric(6,2) default 1.5, shout text generated always as (upper(email)) stored);'
        .'create table posts (id integer generated always as identity primary key, user_id bigint references users on delete cascade, '
        .'slug text collate "C", seen timestamptz(0) default \'2020-01-02 03:04:05+02\');'
        .'create unique index posts_slug on posts (slug);';
    $statements = [
        "insert into users (email) values ('a@b.c') returning *",
        "insert into users (email) values ('a@b.c') returning id",
        "insert into users (email) values ('far too long for ten') returning id",
        "insert into users (email, role) values ('r@b.c', 'owner') returning id",
        "insert into users (email, price) values ('p@b.c', 123456) returning id",
        "insert into users (email, price) values ('q@b.c', 1.005) returning *",
        "insert into users (email, shout) values ('g@b.c', 'x') returning id",
        "insert into posts (user_id, slug) values (1, 'x') returning *",
        'insert into posts (id, user_id) values (9, 1) returning id',
        "insert into posts (user_id, slug) values (1, 'x') returning id",
        'insert into posts (user_id) values (999) returning id',
        'insert into posts (slug) values (null), (null) returning id',
        'delete from users where id = 1 returning id',
        'select * from posts order by id',
    ];
    $file = RoundTrip::of('pgsql', $ddl)['files'][0];

    // The round trip drops its databases, so both are built again.
    $source = Postgres::database($ddl, 'a');
    $copy = Postgres::database('select 1', 'b');
    $path = sys_get_temp_dir().'/'.Engines::databaseName('a').'.behaviour.php';

    try {
        file_put_contents($path, $file);
        config(['phema.schema_file' => $path]);
        app(Loader::class)->load(Postgres::connection($copy), app(SchemaFile::class)->load());

        $expected = postgresBehaviour($source->connection, $statements);

        expect(postgresBehaviour($copy->connection, $statements))->toBe($expected)
            ->and(preg_grep('/^error/', $expected))->toHaveCount(8);
    } finally {
        unlink($path);
    }
});

// The catalogs show a role everything, whether it may use it or not.
it('reads the same as a role without any privilege on the tables', function () {
    $database = Postgres::database(<<<'SQL'
        create table t (id serial primary key, a varchar(255) default 'x' check (a in ('x')), b integer generated always as (id * 2) stored);
        create view v as select a from t;
        create function f() returns integer language sql as 'select 1';
        create sequence s;
        create type mood as enum ('a');
        create policy p on t using (true);
        create statistics st on id, b from t;
        SQL);
    $owner = Postgres::connection($database);
    $inspector = new PostgresInspector;
    $read = fn (Connection $connection): array => [
        $inspector->indexes($connection), $inspector->columnFacts($connection),
        $inspector->foreignKeyFacts($connection), $inspector->problems($connection),
        $connection->getSchemaBuilder()->getColumns('t'),
    ];
    $role = "{$database->name}_reader";
    $owner->statement("drop role if exists {$role}");
    $owner->statement("create role {$role} login password 'phema'");

    try {
        config(['database.connections.phema_reader' => [...config()->array("database.connections.{$database->connection}"), 'username' => $role]]);
        $reader = Postgres::connectionNamed('phema_reader');

        expect($read($reader))->toEqual($read($owner))
            ->and(fn () => $reader->table('t')->count())->toThrow(QueryException::class);
    } finally {
        Postgres::reconnect('phema_reader');
        $owner->statement("drop role {$role}");
    }
});
