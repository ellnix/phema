<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Phema\Tests\Support\Snapshot;
use Phema\Tests\Support\TestDatabase;

/*
 * A round trip is only as good as its snapshot: a loaded database that differs
 * from the source in anything section 2.3 does not list must not pass.
 */
it('tells apart a source and a loaded database that differ', function (string $source, string $loaded) {
    $databases = [TestDatabase::fresh('sqlite', 'a'), TestDatabase::fresh('sqlite', 'b')];

    try {
        DB::connection($databases[0]->connection)->getPdo()->exec($source);
        DB::connection($databases[1]->connection)->getPdo()->exec($loaded);

        expect(Snapshot::of($databases[1]))->not->toBe(Snapshot::of($databases[0], source: true));
    } finally {
        TestDatabase::dropAll($databases);
    }
})->with(function () {
    $t = fn (string $body): string => "create table t ({$body})";

    return [
        'on conflict' => [$t('a integer not null on conflict ignore'), $t('a integer not null')],
        'deferrable' => [$t('id integer primary key autoincrement not null, p integer references t deferrable initially deferred'), $t('id integer primary key autoincrement not null, p integer references t(id)')],
        'a collation' => [$t('a text collate nocase'), $t('a text')],
        'a bracketed collation' => [$t('a text collate [nocase]'), $t('a text')],
        'a collation after a comment' => [$t('a text collate/**/nocase'), $t('a text')],
        'a collation on another column' => [$t('a text collate nocase, b text'), $t('a text, b text collate nocase')],
        'autoincrement' => [$t('id integer primary key autoincrement not null'), $t('id integer not null primary key')],
        'no autoincrement in the loaded one' => [$t('id integer primary key'), $t('id integer not null primary key')],
        'a descending integer key' => [$t('id integer primary key desc'), $t('id integer primary key')],
        'a descending text key' => [$t('id text primary key desc'), $t('id text primary key')],
        'a deeply nested check' => [$t('a integer check (((((a > 0)))))'), $t('a integer')],
        'a deeply nested expression' => [$t('a integer, b integer as (((((a + 1)))))'), $t('a integer, b integer as (((((a + 2)))))')],
        'a check that is only a comment' => [$t('a integer check (a > 0)'), $t('a integer /* check (a > 0) */')],
        'the values of an enum' => [$t("a varchar check (\"a\" in ('x'))"), $t("a varchar check (\"a\" in ('y'))")],
        'a type' => [$t('a text'), $t('a varchar')],
        'an int key' => [$t('a int primary key'), $t('a integer primary key')],
    ];
});
