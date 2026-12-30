<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Phema\Load\LoadBlueprint;
use Phema\Model\Problem;
use Phema\Model\Table;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\Postgres;
use Phema\Translate\PostgresTypes;

$plan = Engines::only('pgsql');

if ($plan->run === []) {
    foreach ($plan->skip as $reason) {
        test('PostgreSQL types')->skip($reason);
    }

    return;
}

afterEach(function () {
    Postgres::dropAll();
});

/**
 * Creates table "t" again through the type map, in a second database.
 *
 * @return array{Table, Table, Connection} The source, the copy and the copy's connection.
 */
function postgresRebuild(string $sql): array
{
    $a = Postgres::database($sql, 'a');
    $b = Postgres::database('create extension if not exists postgis; create extension if not exists vector', 'b');
    $source = Postgres::table(Postgres::connection($a), 't');
    $types = new PostgresTypes;

    // As the loader creates tables: Laravel's own way changes a "?" after a backslash before PHP 8.4.
    app()->bind(Blueprint::class, LoadBlueprint::class);
    Postgres::connection($b)->getSchemaBuilder()->create('t', function (Blueprint $blueprint) use ($source, $types) {
        foreach ($source->columns as $column) {
            $chain = $types->column($column, $source);

            if ($chain instanceof Problem) {
                throw new LogicException($chain->reason);
            }

            Postgres::apply($blueprint, $chain);
        }

        foreach ($source->indexes as $index) {
            if ($index->kind === 'primary' && count($index->columns) > 1) {
                $blueprint->primary($index->columns);
            }
        }
    });

    return [$source, Postgres::table(Postgres::connection($b), 't'), Postgres::connection($b)];
}

const POSTGRES_EXTENSIONS = 'create extension postgis; create extension vector; ';

it('creates the same type through the builder', function (string $type) {
    [$source, $copy] = postgresRebuild(POSTGRES_EXTENSIONS."create table t (c {$type})");

    expect($source->columns[0]->type)->toBe($type)
        ->and($copy->columns[0]->type)->toBe($type);
})->with([
    'smallint', 'integer', 'bigint', 'boolean', 'real', 'double precision',
    'numeric(8,2)', 'numeric(30,0)',
    'character(1)', 'character(26)', 'character varying(1)', 'character varying(255)', 'text',
    'date',
    'timestamp(0) without time zone', 'timestamp(3) without time zone', 'timestamp(6) without time zone',
    'timestamp(0) with time zone', 'timestamp(6) with time zone',
    'time(0) without time zone', 'time(6) without time zone', 'time(0) with time zone', 'time(3) with time zone',
    'json', 'jsonb', 'bytea', 'uuid', 'inet', 'macaddr', 'tsvector',
    'vector', 'vector(3)',
    'geometry', 'geometry(Point)', 'geometry(Point,4326)', 'geometry(Geometry,4326)', 'geometry(PointZ,4326)',
    'geography', 'geography(Point,4326)', 'geography(Geometry,4326)', 'geography(Polygon,4269)',
]);

// The accepted differences of the design, one test each.
it('writes a time type without precision with the default precision of 6', function (string $declared, string $reported) {
    [$source, $copy] = postgresRebuild("create table t (c {$declared})");

    expect($source->columns[0]->type)->toBe($declared)
        ->and($copy->columns[0]->type)->toBe($reported);
})->with([
    ['timestamp without time zone', 'timestamp(6) without time zone'],
    ['timestamp with time zone', 'timestamp(6) with time zone'],
    ['time without time zone', 'time(6) without time zone'],
    ['time with time zone', 'time(6) with time zone'],
]);

it('writes varchar without a length as text', function () {
    [$source, $copy] = postgresRebuild('create table t (c character varying)');

    expect($source->columns[0]->type)->toBe('character varying')
        ->and($copy->columns[0]->type)->toBe('text');
});

it('stores a default the same way', function (string $type, string $default, ?string $value, bool $expression) {
    [$source, $copy] = postgresRebuild(POSTGRES_EXTENSIONS."create table t (c {$type} default {$default})");

    expect([$source->columns[0]->default, $source->columns[0]->defaultIsExpression])->toBe([$value, $expression])
        ->and([$copy->columns[0]->default, $copy->columns[0]->defaultIsExpression])->toBe([$value, $expression]);
})->with([
    ['integer', '0', '0', false],
    ['integer', '-1', '-1', false],
    ['bigint', "'5000000000'", '5000000000', false],
    ['bigint', '0', '0', true],
    ['smallint', "'3'", '3', false],
    ['numeric(8,2)', '1.50', '1.50', false],
    ['numeric(8,2)', "'0'", '0', false],
    ['numeric(8,2)', '0', '0', true],
    ['double precision', "'1.5'", '1.5', false],
    ['double precision', '1.5', '1.5', true],
    ['boolean', 'true', 'true', false],
    ['boolean', 'false', 'false', false],
    ['character varying(20)', "'it''s ? \\'", "it's ? \\", false],
    ['character varying(20)', "''", '', false],
    ['character(3)', "'ab'", 'ab', false],
    ['text', "'now()'", 'now()', false],
    ['text', "'a'::character varying", "'a'::character varying", true],
    ['date', "'2020-01-01'", '2020-01-01', false],
    ['timestamp(6) without time zone', "'2020-01-01 10:00:00'", '2020-01-01 10:00:00', false],
    ['timestamp(0) with time zone', "'2020-01-01 10:00:00+00'", '2020-01-01 10:00:00+00', false],
    ['jsonb', "'{\"a\": 1}'", '{"a": 1}', false],
    ['uuid', "'00000000-0000-0000-0000-000000000000'", '00000000-0000-0000-0000-000000000000', false],
    ['timestamp(6) with time zone', 'now()', 'now()', true],
    ['timestamp(0) without time zone', 'CURRENT_TIMESTAMP(0)', 'CURRENT_TIMESTAMP(0)', true],
    ['text', "timezone('Europe/Rome'::text, now())", "timezone('Europe/Rome'::text, now())", true],
    ['integer', '1 + 1', '(1 + 1)', true],
    ['boolean', '(not true)', '(NOT true)', true],
    ['uuid', 'gen_random_uuid()', 'gen_random_uuid()', true],
]);

it('creates serial and identity columns again', function (string $columns, array $expected) {
    [$source, $copy] = postgresRebuild("create table t ({$columns})");

    $facts = fn (Table $table): array => array_map(
        fn ($column): array => [$column->type, $column->autoIncrement, $column->identity, $column->nullable, $column->default],
        $table->columns,
    );

    expect($facts($source))->toBe($expected)
        ->and($facts($copy))->toBe($expected)
        ->and($copy->indexes)->toEqual($source->indexes);
})->with([
    'bigserial key' => ['id bigserial primary key', [['bigint', true, null, false, null]]],
    'serial key' => ['id serial primary key', [['integer', true, null, false, null]]],
    'smallserial key' => ['id smallserial primary key', [['smallint', true, null, false, null]]],
    'serial in a composite key' => [
        'a serial, b integer, primary key (b, a)',
        [['integer', true, null, false, null], ['integer', false, null, false, null]],
    ],
    'identity key' => ['id bigint generated always as identity primary key', [['bigint', false, 'always', false, null]]],
    'identity by default' => ['id integer generated by default as identity primary key', [['integer', false, 'by default', false, null]]],
    'identity outside the key' => ['n integer generated by default as identity', [['integer', false, 'by default', false, null]]],
    'identity in a composite key' => [
        'a integer generated always as identity, b integer, primary key (a, b)',
        [['integer', false, 'always', false, null], ['integer', false, null, false, null]],
    ],
]);

it('creates enum columns again', function (string $check, array $values) {
    [$source, $copy] = postgresRebuild("create table t (\"Status\" varchar(255) not null {$check})");

    expect($source->columns[0]->enum)->toBe($values)
        ->and($copy->columns[0]->enum)->toBe($values)
        ->and($copy->columns[0]->type)->toBe('character varying(255)');
})->with([
    'several values' => ['check ("Status" in (\'draft\', \'it\'\'s, "new"?\'))', ['draft', 'it\'s, "new"?']],
    'one value' => ['check ("Status" in (\'x\'))', ['x']],
]);

it('creates generated columns, collations and comments again', function () {
    [$source, $copy, $connection] = postgresRebuild(
        'create table t (a integer, b integer generated always as (a * 2) stored, c varchar(10) collate "C"); '
        ."comment on column t.a is 'it''s \\ here'"
    );
    $comment = $connection->scalar("select col_description('t'::regclass, 1)");

    expect($copy->columns[1]->generated)->toBe($source->columns[1]->generated)->toBe('(a * 2)')
        ->and($copy->columns[1]->stored)->toBeTrue()
        ->and($copy->columns[2]->collation)->toBe($source->columns[2]->collation)->toBe('C')
        ->and($comment)->toBe('it\'s \\ here');
});
