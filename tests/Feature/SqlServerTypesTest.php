<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Phema\Dump\SchemaFile;
use Phema\Load\Loader;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\RoundTrip;
use Phema\Tests\Support\SqlServer;
use Phema\Tests\Support\SqlServerEngine;
use Phema\Tests\Support\TestDatabase;

$plan = Engines::only('sqlsrv');

if ($plan->run === []) {
    foreach ($plan->skip as $reason) {
        test('SQL Server types and round trips')->skip($reason);
    }

    return;
}

beforeEach(fn () => SqlServerEngine::register());

/**
 * @param  array{snapshots: array{array<array-key, mixed>, array<array-key, mixed>}, files: array{string, string}}  $result
 */
function sqlServerExpectSame(array $result): void
{
    expect($result['snapshots'][1])->toBe($result['snapshots'][0])
        ->and($result['files'][1])->toBe($result['files'][0]);
}

/**
 * Makes one table for each case, and expects its call among the lines of that table.
 *
 * @param  list<array{string, string}>  $cases  What is declared, and what the file says for it.
 * @param  Closure(string): string  $columns
 */
function expectWritten(array $cases, Closure $columns): void
{
    $name = fn (int $i): string => sprintf('t%02d', $i);
    $ddl = implode("\n", array_map(fn (int $i, array $case): string => "create table {$name($i)} ({$columns($case[0])})", array_keys($cases), $cases));
    $result = RoundTrip::of('sqlsrv', $ddl);

    foreach ($cases as $i => [$declared, $call]) {
        $table = Str::between($result['files'][0], "Schema::create('{$name($i)}'", '});');

        // With what was declared, so that a failure says which case it is.
        expect([$declared, str_contains($table, $call) ? $call : $table])->toBe([$declared, $call]);
    }

    sqlServerExpectSame($result);
}

// Every builder method of the type map: the column as made from SQL, and the call that is written.
// One table each, so that one round trip serves them all.
it('writes each type as its builder call, and loads it back the same', function () {
    expectWritten([
        ['bigint not null', "bigInteger('c');"],
        ['int not null', "integer('c');"],
        ['smallint not null', "smallInteger('c');"],
        ['tinyint not null', "unsignedTinyInteger('c');"],
        ['bigint identity primary key', "bigIncrements('c');"],
        ['int identity primary key', "increments('c');"],
        ['smallint identity primary key', "smallIncrements('c');"],
        ['tinyint identity primary key', "tinyIncrements('c');"],
        ['bit null', "boolean('c')->nullable();"],
        ['decimal(12,4) not null', "decimal('c', 12, 4);"],
        ['numeric(38,0) not null', "decimal('c', 38, 0);"],
        ['float not null', "float('c', 53);"],
        ['float(25) not null', "float('c', 53);"],
        ['real not null', "float('c', 24);"],
        ['float(24) not null', "float('c', 24);"],
        ['nvarchar(40) not null', "string('c', 40);"],
        ['nvarchar(4000) not null', "string('c', 4000);"],
        ['nvarchar(max) not null', "longText('c');"],
        ['nchar(26) not null', "char('c', 26);"],
        ['uniqueidentifier not null', "uuid('c');"],
        ['date not null', "date('c');"],
        ['datetime not null', "dateTime('c', 0);"],
        ['datetime2(1) not null', "dateTime('c', 1);"],
        ['datetime2 not null', "dateTime('c', 7);"],
        ['datetimeoffset not null', "dateTimeTz('c', 0);"],
        ['datetimeoffset(3) not null', "dateTimeTz('c', 3);"],
        ['time not null', "time('c', 0);"],
        ['time(6) not null', "time('c', 6);"],
        ['varbinary(40) not null', "binary('c', 40);"],
        ['binary(16) not null', "binary('c', 16, true);"],
        ['varbinary(max) not null', "binary('c');"],
        ['geometry null', "geometry('c')->nullable();"],
        ['geography null', "geography('c')->nullable();"],
        ['int not null, d as (c + 1)', "computed('d', '([c]+(1))');"],
        ['int not null, d as (isnull(c, 0)) persisted not null', "computed('d', '(isnull([c],(0)))')->persisted();"],
        ['int not null, d as (c * 2) persisted', "computed('d', '([c]*(2))')->persisted();"],
        ['nvarchar(9) collate Latin1_General_BIN2 not null', "string('c', 9)->collation('Latin1_General_BIN2');"],
    ], fn (string $type): string => "c {$type}");
});

// What Laravel creates for each of its methods reads back to one of the above, and stays.
it('round-trips every column the builder can create', function () {
    $result = RoundTrip::of('sqlsrv', function (string $connection): void {
        Schema::connection($connection)->create('t', function (Blueprint $table): void {
            $table->id();
            foreach (['bigInteger', 'integer', 'mediumInteger', 'smallInteger', 'tinyInteger', 'unsignedBigInteger', 'unsignedInteger',
                'unsignedMediumInteger', 'unsignedSmallInteger', 'unsignedTinyInteger', 'year', 'boolean', 'double',
                'tinyText', 'text', 'mediumText', 'longText', 'json', 'jsonb', 'uuid', 'ulid', 'date', 'ipAddress', 'macAddress',
                'geometry', 'geography', 'binary'] as $method) {
                $table->{$method}("c_{$method}");
            }

            $table->string('c_string');
            $table->char('c_char', 3);
            $table->decimal('c_decimal', 10, 3);
            $table->float('c_float', 25);
            $table->rememberToken();
            $table->softDeletes();
            $table->timestamps();

            foreach (['dateTime', 'dateTimeTz', 'timestamp', 'timestampTz', 'time', 'timeTz'] as $method) {
                foreach ([0, 3, 7] as $precision) {
                    $table->{$method}("c_{$method}_{$precision}", $precision);
                }
            }

            $table->binary('c_varbinary', 10);
            $table->binary('c_fixed', 10, true);
            $table->computed('c_computed', 'c_integer + 1');
            $table->computed('c_persisted', 'upper(c_string)')->persisted();
        });
    });

    sqlServerExpectSame($result);
});

it('writes each default as its builder call, and loads it back the same', function () {
    expectWritten([
        ["nvarchar(20) not null default 'it''s'", "default('it\\'s')"],
        ["nvarchar(20) not null default N'日本'", "default('日本')"],
        ["nvarchar(20) not null default ''", "default('')"],
        ['int not null default 5', 'default(5)'],
        ['int not null default -5', 'default(-5)'],
        ["int not null default '5'", 'default(5)'],
        ['tinyint not null default 255', 'default(255)'],
        ['bigint not null default 9223372036854775807', 'default(9223372036854775807)'],
        ['decimal(20,0) not null default 9223372036854775807', "default('9223372036854775807')"],
        ['decimal(8,2) not null default 1.5', "default('1.5')"],
        ['float not null default 2.5', "default('2.5')"],
        ['bit not null default 1', 'default(true)'],
        ["bit not null default '0'", 'default(false)'],
        ['int not null default 1.5', "default(DB::raw('((1.5))'))"],
        ['float not null default 1e10', "default(DB::raw('((1.0000000000000000e+010))'))"],
        ['datetime not null default getdate()', 'useCurrent()'],
        ['datetime2(3) not null default current_timestamp', 'useCurrent()'],
        ['datetimeoffset not null default getdate()', 'useCurrent()'],
        ['date not null default cast(getdate() as date)', 'useCurrent()'],
        ['time not null default getdate()', "default(DB::raw('(getdate())'))"],
        ['int null default null', "integer('c')->nullable();"],
        ['uniqueidentifier not null default newid()', "default(DB::raw('(newid())'))"],
        ["nvarchar(20) not null default 'a' + 'b'", "default(DB::raw('(\\'a\\'+\\'b\\')'))"],
        ["nvarchar(20) not null default upper(N'é')", "default(DB::raw('(upper(N\\'é\\'))'))"],
    ], fn (string $column): string => "id int not null, c {$column}");
});

// The same statement into the source and into the loaded database gives the same row.
it('gives a row the same values in the loaded database', function () {
    $columns = ["nvarchar(20) default N'日本'", "nvarchar(20) default 'it''s'", "nvarchar(20) default ''", "nvarchar(20) default 'a' + 'b'",
        "nvarchar(20) default upper(N'é')", 'int default 5', 'int default -5', "int default '5'", 'int default 1.5', 'tinyint default 255',
        'bigint default 9223372036854775807', 'decimal(20,0) default 9223372036854775807', 'decimal(8,2) default 1.5',
        'float default 2.5', 'float default 1e10', 'bit default 1', "bit default '0'", 'int default null'];
    $ddl = 'create table t (id int not null, '.implode(', ', array_map(fn (int $i, string $column): string => "c{$i} {$column}", array_keys($columns), $columns)).')';
    $row = function (Connection $connection): array {
        SqlServer::run($connection, 'insert into t (id) values (1)');
        $row = (array) $connection->selectOne('select * from t');
        $connection->table('t')->delete();

        return $row;
    };
    $rows = [];

    $result = RoundTrip::of('sqlsrv', function (string $connection) use ($ddl, $row, &$rows): void {
        SqlServer::run(DB::connection($connection), $ddl);
        $rows[] = $row(DB::connection($connection));
    });
    $database = TestDatabase::fresh('sqlsrv', 'b');
    $path = sys_get_temp_dir().'/'.Engines::databaseName('a').'.defaults.php';

    try {
        file_put_contents($path, $result['files'][0]);
        config(['phema.schema_file' => $path]);
        app(Loader::class)->load(DB::connection($database->connection), app(SchemaFile::class)->load());
        $rows[] = $row(DB::connection($database->connection));
    } finally {
        unlink($path);
        $database->drop();
    }

    expect($rows[1])->toBe($rows[0])
        ->and($rows[0]['c0'])->toBe('日本');
});

it('keeps the order and the text of enum values', function () {
    $result = RoundTrip::of('sqlsrv', function (string $connection): void {
        // Laravel writes the values as they are, so a quote is given doubled.
        Schema::connection($connection)->create('t', function (Blueprint $table): void {
            $table->enum('kind', ['z', "it''s", 'a', '日本', '', 'a]b']);
        });
        DB::connection($connection)->table('t')->insert(['kind' => "it's"]);

        expect(fn () => DB::connection($connection)->table('t')->insert(['kind' => 'other']))->toThrow(QueryException::class);
        DB::connection($connection)->table('t')->delete();
    });

    expect($result['files'][0])->toContain("\$table->enum('kind', ['z', 'it\\'\\'s', 'a', '日本', '', 'a]b']);");
    sqlServerExpectSame($result);
});

// Every type of the design's list of problems, by its key.
it('reports each type the builder has no call for', function (string $type) {
    expect(RoundTrip::problems('sqlsrv', "create table t (id int, c {$type})"))->toBe(['column:t.c']);
})->with([
    'varchar(10)', 'varchar(max)', 'char(2)', 'text', 'ntext', 'image', 'xml', 'money', 'smallmoney', 'smalldatetime', 'sql_variant',
    'hierarchyid', 'rowversion', 'sysname', 'datetime2(0)', 'datetimeoffset(0)', 'time(0)',
]);

// Servers before 2025 have neither type.
it('reports the types of SQL Server 2025', function (string $type) {
    $database = TestDatabase::fresh('sqlsrv');

    try {
        $connection = DB::connection($database->connection);

        if ((int) $connection->getServerVersion() < 17) {
            expect(fn () => SqlServer::run($connection, "create table t (id int, c {$type})"))->toThrow(QueryException::class);

            return;
        }
    } finally {
        $database->drop();
    }

    expect(RoundTrip::problems('sqlsrv', "create table t (id int, c {$type})"))->toBe(['column:t.c']);
})->with(['json', 'vector(3)']);

it('reports what else the type map cannot write', function (string $ddl, array $keys) {
    expect(RoundTrip::problems('sqlsrv', $ddl))->toBe($keys);
})->with([
    // The inspector names the type, and the type map does not know it either.
    'an alias type' => ['create type dbo.code from nvarchar(5)
        GO
        create table t (c dbo.code)', ['column:t.c', 'column:t.c', 'type:code']],
    'an enum with a collation' => ["create table t (k nvarchar(255) collate Latin1_General_BIN2 check (k in (N'a')))", ['column:t.k']],
    'an enum with a double quote in its name' => ["create table t ([a\"b] nvarchar(255) check ([a\"b] in (N'a')))", ['column:t.a"b']],
    'identity outside the primary key' => ['create table t (id int primary key, n int identity)', ['column:t.n']],
    'a computed column with a non-ASCII character without N' => ["create table t (a nvarchar(9), b as (a + 'é'))", ['column:t.b']],
]);

// The key of a composite primary key may count in any place.
it('round-trips keys, indexes and foreign keys', function () {
    $result = RoundTrip::of('sqlsrv', 'create table p (a int not null, b int identity not null, constraint pk primary key (a, b));
        create table u (id int identity primary key, code nvarchar(20) null constraint u_code unique, place geography null, n int not null);
        create unique index u_n on u (n, code);
        create index u_code_n on u (code, n);
        create spatial index u_place on u (place);
        create table t (a int null, b int null, u int not null, c int null,
            constraint t_p foreign key (a, b) references p (a, b) on delete set null on update cascade,
            constraint t_u foreign key (u) references u on delete cascade,
            constraint t_c foreign key (c) references u);');

    sqlServerExpectSame($result);
});

it('round-trips odd names and a prefix', function (string $prefix) {
    $result = RoundTrip::of('sqlsrv', "create table pre_t ([Sr No] int primary key, [a[b]]c] int, [say \"hi\"] nvarchar(9) default N'x',
        [select] int, [ü] int index [i x]); create table [pre_Ärger me] (id int identity primary key, t int references pre_t)",
        $prefix === '' ? [] : ['prefix' => $prefix, 'prefix_indexes' => true]);

    sqlServerExpectSame($result);
})->with(['no prefix' => [''], 'a prefix' => ['pre_']]);
