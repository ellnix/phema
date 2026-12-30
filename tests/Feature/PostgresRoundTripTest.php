<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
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

it('writes the same file whatever the session and the database are set to', function () {
    $ddl = (string) file_get_contents(dirname(__DIR__).'/Fixtures/pgsql/literals.sql');
    $plain = RoundTrip::of('pgsql', $ddl);

    $configured = RoundTrip::of('pgsql', function (string $connection) use ($ddl): void {
        $database = Postgres::connectionNamed($connection);
        $database->getPdo()->exec($ddl);

        foreach ([
            "datestyle = 'German'", "intervalstyle = 'sql_standard'", "timezone = 'Asia/Tokyo'", 'extra_float_digits = 0',
            'standard_conforming_strings = off', "bytea_output = 'escape'", "client_encoding = 'LATIN9'",
        ] as $setting) {
            $database->getPdo()->exec("alter database {$database->getDatabaseName()} set {$setting}");
        }

        Postgres::reconnect($connection);
    });

    expect($configured['files'][0])->toBe($plain['files'][0]);
});
