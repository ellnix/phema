<?php

declare(strict_types=1);

use Phema\Model\Column;
use Phema\Model\Database;
use Phema\Model\Problem;
use Phema\Model\Table;
use Phema\Tests\Support\Make;
use Phema\Translate\Call;
use Phema\Translate\Ignore;
use Phema\Translate\PostgresTypes;
use Phema\Translate\Raw;
use Phema\Translate\Translator;

/**
 * @return list<array{string, array<mixed>}>|string The calls, or the reason of the problem.
 */
function postgresChain(Column $column, ?Table $table = null): array|string
{
    $chain = (new PostgresTypes)->column($column, $table ?? Make::table(columns: [$column]));

    return $chain instanceof Problem
        ? $chain->reason
        : array_map(fn (Call $call): array => [$call->method, $call->arguments], $chain);
}

function postgresKeyed(Column $column, string ...$columns): Table
{
    return Make::table(columns: [$column], indexes: [Make::index('primary', array_values($columns), 'primary')]);
}

it('uses an increments method only for a counting column that is the whole primary key', function () {
    $serial = Make::column('id', 'bigint', autoIncrement: true);
    $identity = Make::column('id', 'integer', identity: 'always');

    expect(postgresChain($serial, postgresKeyed($serial, 'id')))->toBe([['bigIncrements', ['id']]])
        ->and(postgresChain($serial, postgresKeyed($serial, 'id', 'b')))->toBe([['bigInteger', ['id']], ['autoIncrement', []]])
        ->and(postgresChain($identity, postgresKeyed($identity, 'id')))->toBe([['increments', ['id']], ['generatedAs', []], ['always', []]])
        ->and(postgresChain($identity, postgresKeyed($identity, 'id', 'b')))->toBe([['integer', ['id']], ['generatedAs', []], ['always', []], ['autoIncrement', []]])
        ->and(postgresChain($identity))->toBe([['integer', ['id']], ['generatedAs', []], ['always', []]]);
});

it('refuses a counting column that the builder cannot create', function (Column $column, string $reason) {
    expect(postgresChain($column, $reason === 'counts up outside the primary key' ? null : postgresKeyed($column, 'id')))->toContain($reason);
})->with([
    [Make::column('id', 'integer', autoIncrement: true), 'counts up outside the primary key'],
    [Make::column('id', 'integer', nullable: true, autoIncrement: true), 'counts up in a way'],
    [Make::column('id', 'numeric(8,0)', autoIncrement: true), 'counts up in a way'],
]);

it('writes literals, expressions and modifiers', function () {
    $column = Make::column('n', 'integer', nullable: true, default: '-3', comment: 'c', collation: 'C');

    expect(postgresChain($column))->toBe([
        ['integer', ['n']], ['nullable', []], ['default', [-3]], ['collation', ['C']], ['comment', ['c']],
    ])
        ->and(postgresChain(Make::column('n', 'bigint', default: '99999999999999999999')))->toBe([['bigInteger', ['n']], ['default', ['99999999999999999999']]])
        ->and(postgresChain(Make::column('b', 'boolean', default: 'false')))->toBe([['boolean', ['b']], ['default', [false]]])
        ->and(postgresChain(Make::column('t', 'text', default: 'now()', defaultIsExpression: true)))->toEqual([['text', ['t']], ['default', [new Raw('now()')]]])
        ->and(postgresChain(Make::column('g', 'integer', generated: '(a * 2)', stored: true)))->toBe([['integer', ['g']], ['storedAs', ['(a * 2)']]])
        ->and(postgresChain(Make::column('g', 'integer', generated: '(a * 2)')))->toBe([['integer', ['g']], ['virtualAs', ['(a * 2)']]]);
});

it('doubles the quotes of enum values, which Laravel does not escape', function () {
    $column = Make::column('s', 'character varying(255)', enum: ['a', "it's"]);

    expect(postgresChain($column))->toBe([['enum', ['s', ['a', "it''s"]]]]);
});

it('refuses what it cannot write exactly', function (Column $column, string $reason) {
    expect(postgresChain($column))->toContain($reason);
})->with([
    'money' => [Make::column(type: 'money'), 'has the type money'],
    'numeric without precision' => [Make::column(type: 'numeric'), 'has the type numeric'],
    'array' => [Make::column(type: 'integer[]'), 'has the type integer[]'],
    'bpchar' => [Make::column(type: 'bpchar'), 'has the type bpchar'],
    'custom type' => [Make::column(type: 'mood'), 'has the type mood'],
    'a type of another schema' => [Make::column(type: 'other.text'), 'has the type other.text'],
    'enum with a backslash' => [Make::column(type: 'character varying(255)', enum: ['a\\b']), 'has the type'],
    'operator with a question mark' => [Make::column(type: 'boolean', default: "(j ? 'a'::text)", defaultIsExpression: true), 'PDO'],
    'generated with a question mark' => [Make::column(type: 'boolean', generated: "(j ?| ARRAY['a'::text])", stored: true), 'PDO'],
    'an attribute of MySQL' => [Make::column(onUpdate: 'CURRENT_TIMESTAMP'), 'cannot be given'],
]);

it('accepts a question mark inside a string', function () {
    expect(postgresChain(Make::column('t', 'text', default: "('a?'::text || 'it''s?')", defaultIsExpression: true)))->toBeArray();
});

it('writes a type of an extension that has its own schema', function () {
    expect(postgresChain(Make::column('g', 'extensions.geography(Point,4326)')))->toBe([['geography', ['g', 'point', 4326]]]);
});

it('keeps a negative scale, which PostgreSQL 15 introduced', function () {
    expect(postgresChain(Make::column('n', 'numeric(5,-2)')))->toBe([['decimal', ['n', 5, -2]]]);
});

it('looks past long strings for a question mark', function () {
    $sql = "((j ? 'k'::text) AND (length('".str_repeat('a', 60_000)."'::text) > 1))";

    expect(postgresChain(Make::column('g', 'boolean', generated: $sql, stored: true)))->toContain('PDO');
});

// The loader's check, made while dumping, so that a dump which succeeds loads again.
it('names a column whose expression loading would refuse', function () {
    $table = Make::table('t', [
        Make::column('c', 'text', default: "'a') , d int default ('b'", defaultIsExpression: true),
        Make::column('kept', 'text', default: 'EXTRACT(";" FROM now())', defaultIsExpression: true),
    ]);

    $problems = (new Translator)->translate(new Database([$table], [], [], 0), new PostgresTypes, new Ignore([]), 'pgsql')->problems;

    expect(array_map(fn (Problem $problem): string => $problem->key(), $problems))->toBe(['column:t.c']);
});
