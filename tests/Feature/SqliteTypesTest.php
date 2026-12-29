<?php

declare(strict_types=1);

use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Phema\Model\Column;
use Phema\Model\Problem;
use Phema\Tests\Support\Make;
use Phema\Tests\Support\RoundTrip;
use Phema\Translate\SqliteTypes;

/*
 * Every entry of the type map creates a column that reads back the declared
 * type it was made for, or the one section 2.3 allows.
 */
it('creates a column with the declared type it was chosen for', function (string $declared, string $method, ?string $expected = null) {
    $result = RoundTrip::of('sqlite', "create table t (id integer primary key autoincrement not null, c {$declared})");

    $sizes = ['string' => ', 255', 'float' => ', 53', 'decimal' => ', 38, 10', 'dateTime' => ', 0', 'time' => ', 0'][$method] ?? '';
    $end = $method === 'enum' ? ', [' : "{$sizes})";

    expect($result['files'][0])->toContain("\$table->{$method}('c'{$end}")
        ->and(data_get($result['snapshots'][0], 'table t.columns.1.type'))->toBe($expected ?? strtolower($declared))
        ->and($result['snapshots'][1])->toBe($result['snapshots'][0])
        ->and($result['files'][1])->toBe($result['files'][0]);
})->with([
    ['integer', 'bigInteger'],
    ['INT', 'bigInteger', 'integer'],
    ['tinyint', 'bigInteger', 'integer'],
    ['smallint', 'bigInteger', 'integer'],
    ['mediumint', 'bigInteger', 'integer'],
    ['bigint', 'bigInteger', 'integer'],
    ['tinyint(1)', 'boolean'],
    ['varchar', 'string'],
    ['text', 'text'],
    ['float', 'float'],
    ['double', 'double'],
    ['numeric', 'decimal'],
    ['datetime', 'dateTime'],
    ['date', 'date'],
    ['time', 'time'],
    ['blob', 'binary'],
    ['geometry', 'geometry'],
    ["varchar check (\"c\" in ('x'))", 'enum', 'varchar'],
]);

it('writes json only where the connection declares it', function (string $declared) {
    $connection = DB::connection();
    $column = Make::column('c', $declared);

    expect((new SqliteTypes($connection))->column($column, Make::table()))->toBeInstanceOf(Problem::class);

    $configured = new SQLiteConnection(fn () => new PDO('sqlite::memory:'), '', '', ["use_native_{$declared}" => true]);
    $chain = (new SqliteTypes($configured))->column($column, Make::table());

    expect($chain instanceof Problem ? null : $chain[0]->method)->toBe($declared);
})->with(['json', 'jsonb']);

it('reports what SQLite columns cannot have', function (Column $column) {
    expect((new SqliteTypes(DB::connection()))->column($column, Make::table()))->toBeInstanceOf(Problem::class);
})->with([
    'a comment' => [Make::column(type: 'text', comment: 'x')],
    'on update' => [Make::column(type: 'datetime', onUpdate: 'CURRENT_TIMESTAMP')],
    'invisibility' => [Make::column(type: 'text', invisible: true)],
    'an SRID' => [Make::column(type: 'geometry', srid: 4326)],
    'identity' => [Make::column(type: 'integer', identity: 'always')],
    'an enum on another type' => [Make::column(type: 'text', enum: ['a'])],
    'an unknown type' => [Make::column(type: 'money')],
]);

it('keeps defaults as the values they are', function (string $definition, string $line) {
    $result = RoundTrip::of('sqlite', "create table t (c {$definition})");

    expect($result['files'][0])->toContain($line)
        ->and($result['snapshots'][1])->toBe($result['snapshots'][0]);
})->with([
    'a string' => ["varchar default 'it''s'", "->default('it\\'s')"],
    'a quoted number' => ["integer default '5'", '->default(5)'],
    'a number too large' => ["integer default '99999999999999999999'", "->default('99999999999999999999')"],
    'a number' => ['integer default 5', "->default(DB::raw('5'))"],
    'a boolean' => ["tinyint(1) default '0'", '->default(false)'],
    'the current time' => ['datetime default CURRENT_TIMESTAMP', '->useCurrent()'],
    'the current time on a date' => ['date default CURRENT_TIMESTAMP', "->default(DB::raw('CURRENT_TIMESTAMP'))"],
    'an expression' => ['integer default (1 + 2)', "->default(DB::raw('(1 + 2)'))"],
    'null as written' => ['integer default null', "->default(DB::raw('null'))"],
]);

it('does not write the collation a column has anyway', function () {
    $file = RoundTrip::of('sqlite', 'create table t (c text collate BINARY)')['files'][0];

    expect($file)->toContain("->text('c')->nullable();");
});
