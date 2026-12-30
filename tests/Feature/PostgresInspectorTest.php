<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Phema\Engines as Phema;
use Phema\Model\Index;
use Phema\Model\Problem;
use Phema\Read\PostgresInspector;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\Postgres;
use Phema\Translate\PostgresTypes;

$plan = Engines::only('pgsql');

if ($plan->run === []) {
    foreach ($plan->skip as $reason) {
        test('the PostgreSQL inspector')->skip($reason);
    }

    return;
}

afterEach(function () {
    Postgres::dropAll();
});

/**
 * @return list<string>
 */
function postgresProblemKeys(string $sql, string $prefix = ''): array
{
    $database = Postgres::database($sql);

    if ($prefix !== '') {
        config(["database.connections.{$database->connection}.prefix" => $prefix]);
        DB::purge($database->connection);
    }

    $keys = array_map(
        fn (Problem $problem): string => $problem->key(),
        (new PostgresInspector)->problems(Postgres::connection($database)),
    );
    sort($keys);

    return $keys;
}

it('is registered for the pgsql driver', function () {
    $connection = Postgres::connection(Postgres::database('select 1'));

    expect((new Phema)->inspector($connection))->toBeInstanceOf(PostgresInspector::class)
        ->and((new Phema)->typeMap($connection))->toBeInstanceOf(PostgresTypes::class);
});

it('finds nothing wrong with what the builder creates', function () {
    $nulls = Postgres::version() >= 15 ? 'nulls not distinct' : '';

    expect(postgresProblemKeys(<<<SQL
        create extension postgis;
        create extension vector;
        create table users (id bigserial primary key, uuid uuid unique, ip inet, at timestamp(0) default current_timestamp);
        comment on table users is 'who';
        create table posts (
            id bigint generated always as identity,
            user_id bigint not null references users on delete cascade deferrable initially deferred,
            status varchar(255) not null default 'a' check (status in ('a', 'b')),
            title varchar(200) collate "C",
            body text,
            slug text generated always as (lower(body)) stored,
            meta jsonb,
            place geometry(point, 4326),
            embedding vector(3),
            words tsvector,
            primary key (id, user_id),
            unique {$nulls} (title) deferrable
        );
        create unique index posts_slug on posts (slug);
        create index posts_body on posts (body);
        create index posts_meta on posts using gin (meta);
        create index posts_words on posts using gin (words);
        create index posts_hash on posts using hash (body);
        create index posts_place on posts using gist (place);
        create index posts_search on posts using gin ((to_tsvector('english', title) || to_tsvector('english', body)));
        create index posts_embedding on posts using hnsw (embedding vector_cosine_ops);
        SQL))->toBe([]);
});

it('describes every index with a builder form', function () {
    $distinct = Postgres::version() >= 15;
    $nulls = $distinct ? 'nulls not distinct' : '';
    $database = Postgres::database(<<<SQL
        create extension postgis;
        create extension vector;
        create table "Posts" (
            "Id" integer, b integer, title varchar(200), body text, code char(3),
            place geography(point), shape geometry, embedding vector(3),
            constraint pk primary key (b, "Id")
        );
        alter table "Posts" add constraint u_later unique (title) deferrable initially deferred;
        alter table "Posts" add constraint u_now unique (b) deferrable;
        create unique index "u_Plain" on "Posts" (body) {$nulls};
        create index i_btree on "Posts" (b, title);
        create index i_hash on "Posts" using hash (title);
        create index i_brin on "Posts" using brin (b);
        create index s_both on "Posts" using gist (shape, place);
        create index v_cos on "Posts" using hnsw (embedding vector_cosine_ops);
        create index v_ivf on "Posts" using ivfflat (embedding);
        create index f_one on "Posts" using gin (to_tsvector('english', title));
        create index f_three on "Posts" using gin ((to_tsvector('german', body) || to_tsvector('german', code) || to_tsvector('german', "Id"::text)));
        SQL);
    $connection = Postgres::connection($database);
    $indexes = (new PostgresInspector)->indexes($connection)['Posts'];

    $described = array_map(fn (Index $index): array => [
        $index->name, $index->columns, $index->kind, $index->algorithm, $index->language,
        $index->nullsNotDistinct, $index->deferrable,
    ], $indexes);

    expect($described)->toBe([
        ['f_one', ['title'], 'fulltext', null, null, false, null],
        ['i_brin', ['b'], 'index', 'brin', null, false, null],
        ['i_btree', ['b', 'title'], 'index', null, null, false, null],
        ['i_hash', ['title'], 'index', 'hash', null, false, null],
        ['primary', ['b', 'Id'], 'primary', null, null, false, null],
        ['s_both', ['shape', 'place'], 'spatial', null, null, false, null],
        ['u_Plain', ['body'], 'unique', null, null, $distinct, null],
        ['u_later', ['title'], 'unique', null, null, false, 'deferred'],
        ['u_now', ['b'], 'unique', null, null, false, 'immediate'],
        ['v_cos', ['embedding'], 'vector', null, null, false, null],
        ['v_ivf', ['embedding'], 'index', 'ivfflat', null, false, null],
    ])
        // "f_three" casts an integer, which fullText() never does.
        ->and(array_map(fn (Problem $problem): string => $problem->key(), (new PostgresInspector)->problems($connection)))
        ->toBe(['index:Posts.f_three']);
});

it('reads the columns of a full-text index over several columns in order', function () {
    $connection = Postgres::connection(Postgres::database(<<<'SQL'
        create table t (a varchar(10), "B" text, c char(5));
        create index f on t using gin ((to_tsvector('german', c) || to_tsvector('german', a) || to_tsvector('german', "B")));
        SQL));
    $index = (new PostgresInspector)->indexes($connection)['t'][0];

    expect([$index->kind, $index->columns, $index->language])->toBe(['fulltext', ['c', 'a', 'B'], 'german']);
});

it('tells what Laravel hides about foreign keys', function () {
    $connection = Postgres::connection(Postgres::database(<<<'SQL'
        create table users (id integer primary key);
        create table posts (a integer, b integer, c integer);
        alter table posts add constraint "A" foreign key (a) references users deferrable;
        alter table posts add constraint b foreign key (b) references users deferrable initially deferred;
        alter table posts add constraint c foreign key (c) references users not valid;
        SQL));

    expect((new PostgresInspector)->foreignKeyFacts($connection))->toBe(['posts' => [
        'A' => ['deferrable' => 'immediate', 'notValid' => false],
        'b' => ['deferrable' => 'deferred', 'notValid' => false],
        'c' => ['deferrable' => null, 'notValid' => true],
    ]]);
});

it('reports what the model cannot hold', function (string $sql, array $keys) {
    expect(postgresProblemKeys($sql))->toBe($keys);
})->with([
    // Objects.
    'view' => ['create view v as select 1 as a', ['view:v']],
    'materialized view with an index' => ['create materialized view v as select 1 as a; create index on v (a)', ['view:v']],
    'function, overloaded' => [
        "create function f(a int) returns int language sql as 'select 1'; create function f(a text) returns int language sql as 'select 1'",
        ['function:f', 'function:f#2'],
    ],
    'procedure' => ["create procedure p() language sql as 'select 1'", ['procedure:p']],
    'aggregate' => ['create aggregate total (int) (sfunc = int4pl, stype = int)', ['function:total']],
    'sequence' => ['create sequence s', ['sequence:s']],
    'enum type and its column' => [
        "create type mood as enum ('a'); create table t (m mood); create index on t (m)", ['type:mood'],
    ],
    'domain' => ['create domain word64 as varchar(64); create table t (w word64)', ['type:word64']],
    'composite and range types' => ['create type pair as (a int, b int); create type span as range (subtype = int)', ['type:pair', 'type:span']],
    'collation' => ['create collation c (locale = \'C\')', ['collation:c']],
    'operator' => ['create operator === (leftarg = int, rightarg = int, function = int4eq)', ['operator:===']],
    'text search configuration' => ['create text search configuration c (copy = english)', ['tsconfig:c']],
    'foreign table' => [
        'create foreign data wrapper w; create server s foreign data wrapper w; create foreign table remote (a int) server s',
        ['table:remote'],
    ],
    // Tables.
    'partitions' => [
        'create table events (at int) partition by range (at); create table events_1 partition of events for values from (0) to (1)',
        ['partition:events', 'partition:events_1'],
    ],
    'inheritance' => ['create table a (id int); create table b () inherits (a)', ['option:b.inherits']],
    'unlogged' => ['create unlogged table t (a int)', ['option:t.persistence']],
    'storage parameters' => ['create table t (a int) with (fillfactor = 50)', ['option:t.storage']],
    'toast parameters' => ['create table t (a text) with (toast.autovacuum_enabled = false)', ['option:t.storage']],
    'typed table' => ['create type r as (a int); create table t of r', ['option:t.of_type', 'type:r']],
    'replica identity' => ['create table t (a int); alter table t replica identity full', ['option:t.replica_identity']],
    'row-level security' => [
        'create table t (a int); alter table t enable row level security; create policy p on t using (true)',
        ['option:t.row_level_security', 'policy:t.p'],
    ],
    'clustering' => ['create table t (a int); create index i on t (a); alter table t cluster on i', ['option:t.cluster']],
    'disabled key triggers' => [
        'create table u (id int primary key); create table t (u int references u); alter table t disable trigger all',
        ['option:t.disabled_triggers'],
    ],
    'trigger' => [
        "create function f() returns trigger language plpgsql as 'begin return new; end';
        create table t (a int); create trigger tr before insert on t for each row execute function f();
        create constraint trigger ct after insert on t for each row execute function f()",
        ['function:f', 'trigger:t.ct', 'trigger:t.tr'],
    ],
    'rule' => ['create table t (a int); create rule r as on insert to t do instead nothing', ['rule:t.r']],
    'extended statistics' => ['create table t (a int, b int); create statistics s on a, b from t', ['statistics:t.s']],
    'publication' => ['create table t (a int); create publication p for table t', ['publication:t.p']],
    // Columns.
    'column storage' => ['create table t (a text); alter table t alter a set storage external', ['option:t.a.storage']],
    'column compression' => ['create table t (a text compression pglz)', ['option:t.a.compression']],
    'column statistics' => ['create table t (a int); alter table t alter a set statistics 10', ['option:t.a.statistics']],
    'column attributes' => ['create table t (a int); alter table t alter a set (n_distinct = 1)', ['option:t.a.attributes']],
    'default from a standalone sequence' => [
        "create sequence s; create table t (a int default nextval('s'))", ['column:t.a', 'sequence:s'],
    ],
    'default that does more than count' => [
        "create table t (a serial primary key); alter table t alter a set default nextval('t_a_seq') + 1",
        ['column:t.a', 'sequence:t_a_seq'],
    ],
    'shared sequence' => [
        "create table t (a serial primary key); create table u (b int default nextval('t_a_seq'))",
        ['column:u.b', 'option:t.a.sequence'],
    ],
    'sequence with another start' => [
        'create table t (a serial primary key); alter sequence t_a_seq start 10', ['option:t.a.sequence'],
    ],
    'sequence with a cache' => ['create table t (a serial); alter sequence t_a_seq cache 5', ['option:t.a.sequence']],
    'sequence of another type' => [
        "create table t (a int primary key); create sequence s owned by t.a; alter table t alter a set default nextval('s')",
        ['option:t.a.sequence'],
    ],
    'sequence with a comment' => [
        "create table t (a serial); comment on sequence t_a_seq is 'x'", ['option:t.a.sequence'],
    ],
    'owned sequence without a default' => [
        'create table t (a int); create sequence s owned by t.a', ['sequence:s'],
    ],
    'identity with options' => [
        'create table t (a int generated always as identity (increment by 2))', ['option:t.a.sequence'],
    ],
    'extension function in a default' => [
        'create extension pgcrypto; create table t (a text default gen_salt(\'bf\'))', ['column:t.a'],
    ],
    'extension operator in a generated column' => [
        "create extension postgis; create table t (a geometry, b float generated always as (a <-> 'POINT(0 0)'::geometry) stored)",
        ['column:t.b'],
    ],
    // Expressions that need something the file cannot create.
    'default casting through an extension type' => [
        "create extension citext; create table t (d text default ('X'::citext)::text)", ['column:t.d'],
    ],
    'default calling a function of another schema' => [
        "create schema other; create function other.f() returns int language sql as 'select 1'; create table t (b int default other.f())",
        ['column:t.b'],
    ],
    'default casting to a type of another schema' => [
        "create schema other; create type other.mood as enum ('a'); create table t (b text default ('a'::other.mood)::text)",
        ['column:t.b'],
    ],
    'default calling a function that could be ignored' => [
        "create function f() returns int language sql as 'select 1'; create table t (b int default f())",
        ['column:t.b', 'function:f'],
    ],
    'default naming another table' => ["create table u (a int); create table t (b oid default 'u'::regclass)", ['column:t.b']],
    'generated column that reads an unlimited varchar' => [
        "create table t (a varchar, \"B\" varchar, c text generated always as (upper(a) || 'x') stored, d text generated always as (\"B\"::text) stored)",
        ['column:t.c', 'column:t.d'],
    ],
    'generated columns that the server casts differently' => [
        "create table t (d varchar, k int,
            a varchar generated always as (coalesce(d, 'x')) stored,
            b text generated always as (case when k > 1 then d else 'n' end) stored,
            c varchar generated always as (greatest(d, 'b')) stored,
            same varchar generated always as (d) stored)",
        ['column:t.a', 'column:t.b', 'column:t.c'],
    ],
    'a type of another schema that prints like a builtin one' => [
        'create schema other; create domain other.uuid as text; create table t (a other.uuid); set search_path = public, other, pg_catalog',
        ['column:t.a'],
    ],
    // Constraints.
    'check like an enum, but not one' => [
        "create table t (a varchar(255) check (a <> all (array['x', 'y'])), b varchar(255) check (b = 'x' or b = 'y'),
            c text check (c in ('x', 'y')), d varchar(20) check (d in ('x', 'y')), e varchar(255) check (e in ('x', null)),
            f varchar(255) check (f ~ '^O\\.[0-9]+$'))",
        ['check:t.t_a_check', 'check:t.t_b_check', 'check:t.t_c_check', 'check:t.t_d_check', 'check:t.t_e_check', 'check:t.t_f_check'],
    ],
    'enum-shaped check that is not validated or not inherited' => [
        "create table t (a varchar(255), b varchar(255) check (b in ('x')) no inherit);
        alter table t add constraint c check (a in ('x')) not valid",
        ['check:t.c', 'check:t.t_b_check'],
    ],
    'second enum check' => [
        "create table t (a varchar(255) constraint one check (a in ('x')) constraint two check (a in ('y')))",
        ['check:t.two'],
    ],
    'exclusion' => ['create table t (a int, constraint e exclude using btree (a with =))', ['exclusion:t.e']],
    'forced row-level security without enabled' => [
        'create table t (a int); alter table t force row level security', ['option:t.row_level_security'],
    ],
    'collation of another schema' => [
        "create schema other; create collation other.c (locale = 'C'); create table t (a text collate other.c)", ['column:t.a'],
    ],
    'match full' => [
        'create table u (id int primary key); create table t (u int, constraint f foreign key (u) references u match full)',
        ['foreign:t.f'],
    ],
    // Indexes.
    'an index that is not valid' => [
        "create table t (a int); create index i on t (a); update pg_index set indisvalid = false where indexrelid = 'i'::regclass",
        ['index:t.i'],
    ],
    'operator class options of an index column' => [
        'create table t (a tsvector); create index i on t using gist (a tsvector_ops (siglen = 100))', ['index:t.i'],
    ],
    'statistics target of an index column' => [
        "create table t (a text); create index i on t using gin (to_tsvector('english', a)); alter index i alter column 1 set statistics 10",
        ['index:t.i'],
    ],
    'partial index' => ['create table t (a int); create index i on t (a) where a > 0', ['index:t.i']],
    'expression index' => ['create table t (a text); create index i on t (lower(a))', ['index:t.i']],
    'descending index' => ['create table t (a int); create index i on t (a desc)', ['index:t.i']],
    'nulls first index' => ['create table t (a int); create index i on t (a nulls first)', ['index:t.i']],
    'include' => ['create table t (a int, b int); create unique index i on t (a) include (b)', ['index:t.i']],
    'primary key with include' => ['create table t (a int, b int, primary key (a) include (b))', ['primary:t']],
    'index storage parameters' => ['create table t (a int); create index i on t (a) with (fillfactor = 50)', ['index:t.i']],
    'operator class' => ['create table t (a text); create index i on t (a text_pattern_ops)', ['index:t.i']],
    'GiST with an operator class' => ['create table t (a inet); create index i on t using gist (a inet_ops)', ['index:t.i']],
    'index collation' => ['create table t (a text); create index i on t (a collate "C")', ['index:t.i']],
    'full-text index that is not GIN' => [
        "create table t (a text); create index i on t using gist (to_tsvector('english', a))", ['index:t.i'],
    ],
    'full-text index in two languages' => [
        "create table t (a text, b text); create index i on t using gin ((to_tsvector('english', a) || to_tsvector('german', b)))",
        ['index:t.i'],
    ],
    'full-text index with more than the columns' => [
        "create table t (a text); create index i on t using gin ((to_tsvector('english', a) || to_tsvector('english', 'x')))",
        ['index:t.i'],
    ],
    'full-text index that joins its columns the other way round' => [
        "create table t (a text, b text, c text);
        create index i on t using gin ((to_tsvector('english', a) || (to_tsvector('english', b) || to_tsvector('english', c))))",
        ['index:t.i'],
    ],
    'extension operator class' => [
        'create extension pg_trgm; create table t (a text); create index i on t using gin (a gin_trgm_ops)', ['index:t.i'],
    ],
    'default operator class of another extension' => [
        'create extension btree_gin; create table t (a int); create index i on t using gin (a)', ['index:t.i'],
    ],
    'vector index with another distance' => [
        'create extension vector; create table t (a vector(3)); create index i on t using hnsw (a vector_l2_ops)', ['index:t.i'],
    ],
]);

it('reports the copies of a key that PostgreSQL keeps for each partition of its target', function () {
    $connection = Postgres::connection(Postgres::database(<<<'SQL'
        create table events (id int primary key) partition by range (id);
        create table events_1 partition of events for values from (0) to (10);
        create table t (event_id int constraint f references events);
        SQL));
    $keys = array_map(fn (Problem $problem): string => $problem->key(), (new PostgresInspector)->problems($connection));
    $names = array_column($connection->getSchemaBuilder()->getForeignKeys('t'), 'name');
    $reported = array_map(fn (string $name): string => "foreign:t.{$name}", array_values(array_filter($names, is_string(...))));

    // Laravel lists the copy next to the key itself; only the copy is a problem.
    expect($reported)->toHaveCount(2)
        ->and(array_values(array_intersect($keys, $reported)))->toBe(array_values(array_diff($reported, ['foreign:t.f'])));
});

it('reads the same whatever the session is set to', function () {
    $database = Postgres::database(<<<'SQL'
        create table t (
            d date default '2020-01-02', at timestamptz default '2020-01-02 03:04:05+02', f double precision default '0.1234567890123456',
            s text default 'q\z', b bytea default 'abc', i interval default '1 day 2 hours', g text generated always as ('a\b' || 'c') stored,
            e varchar(255) check (e in ('x\y', 'z'))
        );
        SQL);
    $inspector = new PostgresInspector;
    $read = fn (): array => [$inspector->columnFacts(Postgres::connection($database)), $inspector->problems(Postgres::connection($database))];
    $expected = $read();

    foreach ([
        "datestyle = 'SQL, DMY'", "intervalstyle = 'iso_8601'", "timezone = 'Asia/Tokyo'", 'extra_float_digits = 0',
        'standard_conforming_strings = off', 'quote_all_identifiers = on', "bytea_output = 'escape'",
    ] as $setting) {
        Postgres::connection($database)->getPdo()->exec("alter database {$database->name} set {$setting}");
    }

    DB::purge($database->connection);

    expect(data_get($expected[0], 't.d.default'))->toBe('2020-01-02')
        ->and(data_get($expected[0], 't.s.default'))->toBe('q\\z')
        ->and($read())->toEqual($expected)
        // The caller's settings are put back.
        ->and(Postgres::connection($database)->scalar('show datestyle'))->toBe('SQL, DMY')
        ->and(Postgres::connection($database)->transactionLevel())->toBe(0);
});

it('reads through a connection that stringifies what it fetches', function () {
    $database = Postgres::database('create table t (id serial primary key, a integer generated always as identity); create index i on t (a)');
    $connection = Postgres::connection($database);
    $inspector = new PostgresInspector;
    $expected = [$inspector->indexes($connection), $inspector->columnFacts($connection)];
    $connection->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);

    expect([$inspector->indexes($connection), $inspector->columnFacts($connection)])->toEqual($expected)
        ->and($inspector->problems($connection))->toBe([]);
});

it('leaves a transaction of the caller as it was', function () {
    $connection = Postgres::connection(Postgres::database('create table t (a integer)'));

    $connection->transaction(function () use ($connection) {
        $connection->statement("set local datestyle = 'German'");
        (new PostgresInspector)->problems($connection);

        expect($connection->scalar('show datestyle'))->toStartWith('German')
            ->and($connection->transactionLevel())->toBe(1);
    });
});

it('accepts expressions that loading can evaluate', function () {
    expect(postgresProblemKeys(<<<'SQL'
        create extension postgis;
        create extension vector;
        create table t (
            v vector(2) default '[1,2]', w vector(2) default array[1, 2]::vector, p geometry(point, 4326) default 'SRID=4326;POINT(1 1)',
            body text, words tsvector generated always as (to_tsvector('english', body)) stored, u uuid default gen_random_uuid()
        );
        SQL))->toBe([]);
});

it('reports a sequence that is logged differently from its table', function () {
    // Before PostgreSQL 15 a serial column of an unlogged table gets a logged sequence.
    [$sql, $keys] = Postgres::version() >= 15
        ? ['create table t (a serial); alter sequence t_a_seq set unlogged', ['option:t.a.sequence']]
        : ['create unlogged table t (a serial)', ['option:t.a.sequence', 'option:t.persistence']];

    expect(postgresProblemKeys($sql))->toBe($keys);
});

$version = Postgres::runningVersion();

if ($version >= 15) {
    it('reports a key that sets only some columns when its target is deleted', function () {
        expect(postgresProblemKeys(
            'create table u (a int, b int, primary key (a, b));'
            .' create table t (a int, b int, constraint f foreign key (a, b) references u on delete set null (a))',
        ))->toBe(['foreign:t.f']);
    });
}

if ($version >= 18) {
    it('reports what PostgreSQL 18 adds to constraints', function (string $sql, array $keys) {
        expect(postgresProblemKeys($sql))->toBe($keys);
    })->with([
        'a key that is not enforced' => [
            'create table u (id int primary key); create table t (u int constraint f references u not enforced)',
            ['foreign:t.f'],
        ],
        'a primary key WITHOUT OVERLAPS' => [
            'create table t (a int4range, b int4range, primary key (a, b without overlaps))', ['primary:t'],
        ],
        'a unique constraint WITHOUT OVERLAPS' => [
            'create table t (a int4range, b int4range, constraint u unique (a, b without overlaps))', ['index:t.u'],
        ],
        'NOT NULL that is not validated' => [
            'create table t (a int); alter table t add constraint n not null a not valid', ['option:t.a.not_null'],
        ],
        'NOT NULL that is not inherited' => ['create table t (a int not null no inherit)', ['option:t.a.not_null']],
    ]);
}

it('never reads a replica', function () {
    $database = Postgres::database(<<<'SQL'
        create table t (a integer default 1);
        create index i on t (a) where a > 0;
        create view v as select a from t;
        SQL);
    $replica = Postgres::database('select 1', 'b');
    $inspector = new PostgresInspector;
    $read = fn (Connection $connection): array => [
        $inspector->indexes($connection), $inspector->columnFacts($connection),
        $inspector->foreignKeyFacts($connection), $inspector->problems($connection),
    ];
    $expected = $read(Postgres::connection($database));
    $config = config()->array("database.connections.{$database->connection}");
    config(["database.connections.{$database->connection}" => [
        ...$config,
        // No current schema there, so that even "select current_schema()" shows where it went.
        'read' => ['database' => $replica->name, 'search_path' => 'missing'],
        'write' => ['database' => $database->name],
    ]]);
    Postgres::reconnect($database->connection);
    $connection = Postgres::connection($database);

    // The replica is empty, so anything read from it would be missing. The reading transaction keeps
    // every query off it, and the queries ask for the write connection besides.
    expect($connection->scalar("select to_regclass('public.t')"))->toBeNull()
        ->and($read($connection))->toEqual($expected)
        ->and($expected[3])->toHaveCount(2);
});

it('says why, once for each key', function () {
    $connection = Postgres::connection(Postgres::database('create table t (a int); create index i on t (a desc) where a > 0'));

    expect((new PostgresInspector)->problems($connection))->toEqual([
        new Problem('index', 't', 'i', 'is a partial index; sorts a column in another direction than the default'),
    ]);
});

it('skips what an extension owns', function () {
    expect(postgresProblemKeys('create extension postgis; create extension citext; create extension pg_trgm'))->toBe([]);
});

it('looks only at the current schema, which is not the first of the search path', function () {
    $database = Postgres::database(<<<'SQL'
        create table t (a int);
        create schema other;
        create table other.t (b serial, c int);
        create index i on other.t (c desc);
        create view other.v as select 1;
        create type other.mood as enum ('a');
        SQL);
    config(["database.connections.{$database->connection}.search_path" => 'missing,public,other']);
    DB::purge($database->connection);
    $connection = Postgres::connection($database);
    $inspector = new PostgresInspector;

    expect($inspector->problems($connection))->toBe([])
        ->and($inspector->indexes($connection))->toBe([])
        ->and($inspector->columnFacts($connection))->toBe(['t' => ['a' => [
            'autoIncrement' => false, 'identity' => null, 'collation' => null,
        ]]]);
});

it('keys tables without the prefix and leaves unprefixed ones out', function () {
    $keys = postgresProblemKeys(<<<'SQL'
        create table app_posts (a int);
        create index i on app_posts (a desc);
        create table theirs (a int);
        create index j on theirs (a desc);
        create sequence theirs_alone;
        create table mine (b serial);
        create view app_report as select 1;
        SQL, 'app_');

    // Objects outside tables keep their names.
    expect($keys)->toBe(['index:posts.i', 'sequence:theirs_alone', 'view:app_report']);
});

it('stops when there is no current schema', function (string $method) {
    $database = Postgres::database('select 1');
    config(["database.connections.{$database->connection}.search_path" => 'missing']);
    DB::purge($database->connection);

    (new PostgresInspector)->{$method}(Postgres::connection($database));
})->with(['indexes', 'columnFacts', 'foreignKeyFacts', 'problems'])
    ->throws(RuntimeException::class, 'no current schema');
