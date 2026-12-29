<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Phema\Tests\Support\RoundTrip;

/*
 * The DDL SQLite keeps after Laravel has altered a table is not the DDL it
 * writes when creating one.
 */
it('round-trips tables that Laravel altered', function () {
    $result = RoundTrip::of('sqlite', function (string $connection): void {
        $schema = Schema::connection($connection);
        $schema->create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->default("O'Brien");
        });
        $schema->create('posts', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->integer('views')->default(0);
            $table->timestamp('seen_at')->useCurrent();
            $table->integer('doubled')->virtualAs('views * 2');
            $table->string('slug')->nullable()->unique();
        });
        $schema->table('posts', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body')->nullable()->collation('nocase');
        });
        $schema->table('posts', function (Blueprint $table): void {
            $table->string('title', 100)->default('untitled')->change();
            $table->renameColumn('body', 'content');
        });
        $schema->table('users', function (Blueprint $table): void {
            $table->boolean('admin')->default(false);
        });
        $schema->rename('users', 'people');
    });

    expect($result['snapshots'][1])->toBe($result['snapshots'][0])
        ->and($result['files'][1])->toBe($result['files'][0]);
});

it('writes byte-identical files for the same database twice', function () {
    $ddl = 'create table b (id integer primary key autoincrement not null, a_id integer references b (id));'
        .'create unique index z on b (a_id); create index a on b (a_id);';

    expect(RoundTrip::of('sqlite', $ddl)['files'][0])->toBe(RoundTrip::of('sqlite', $ddl)['files'][0]);
});

it('is stable once WITHOUT ROWID is ignored', function () {
    config(['phema.ignore' => ['option:t.without_rowid']]);

    $result = RoundTrip::of('sqlite', 'create table t (id integer not null primary key) without rowid');

    expect($result['files'][0])->toContain("\$table->bigIncrements('id');")
        ->and($result['files'][1])->toBe($result['files'][0]);
});

it('takes a very long default', function () {
    $long = str_repeat('a', 100_000);

    $result = RoundTrip::of('sqlite', "create table t (a text default '{$long}')");

    expect($result['files'][0])->toContain($long)
        ->and($result['snapshots'][1])->toBe($result['snapshots'][0]);
});

it('round-trips under a table prefix', function (bool $prefixIndexes) {
    $result = RoundTrip::of(
        'sqlite',
        'create table app_users (id integer primary key autoincrement not null, email varchar not null unique);'
        .'create table app_posts (user_id integer not null references app_users (id))',
        ['prefix' => 'app_', 'prefix_indexes' => $prefixIndexes],
    );

    expect($result['files'][0])->toContain("Schema::create('users'")
        ->and($result['snapshots'][1])->toBe($result['snapshots'][0])
        ->and($result['files'][1])->toBe($result['files'][0]);
})->with([true, false]);
