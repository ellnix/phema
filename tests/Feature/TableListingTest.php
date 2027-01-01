<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Events\StatementPrepared;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Phema\Read\TableListing;
use Phema\Tests\Support\Ddl;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\RoundTrip;
use Phema\Tests\Support\SqlServerEngine;
use Phema\Tests\Support\TestDatabase;

/*
 * The listing copies queries of Laravel's, so it has to report what Laravel
 * does. A Laravel release that reads differently fails here. It differs only
 * where Laravel reads a foreign key wrongly: it splits a column name at a
 * comma, loses what the server cuts off at group_concat_max_len, and in
 * releases that do not compare the table mixes up keys that share a name.
 */
// Until the release that supports it, only a test registers SQL Server.
beforeEach(fn () => SqlServerEngine::register());

$plan = Engines::only('sqlite', 'pgsql', 'mysql', 'mariadb', 'sqlsrv');

if ($plan->run === []) {
    foreach ($plan->skip as $reason) {
        test('the table listing')->skip($reason);
    }

    return;
}

/**
 * @param  Closure(Connection, TestDatabase): void  $test
 * @param  array<string, mixed>  $settings
 */
function withListed(string $engine, string $ddl, Closure $test, array $settings = []): void
{
    $database = TestDatabase::fresh($engine, 'a', $settings);

    try {
        $connection = DB::connection($database->connection);
        Ddl::run($connection, $ddl);
        $test($connection, $database);
    } finally {
        $database->drop();
    }
}

/**
 * Where the listing differs from Laravel on SQL Server, on purpose: Laravel
 * reports bytes and display widths, the listing the declared length and scale.
 *
 * @param  array<string, mixed>  $column
 * @return array<string, mixed>
 */
function asDeclaredOnSqlServer(array $column): array
{
    // A time's display width is that of the value without a fraction, then a dot and the digits.
    $whole = ['datetime2' => 19, 'datetimeoffset' => 26, 'time' => 8];
    $type = is_string($column['type']) ? $column['type'] : '';

    if (preg_match('/^(nchar|nvarchar|datetime2|datetimeoffset|time)\((\d+)\)$/', $type, $match) === 1) {
        $number = isset($whole[$match[1]]) ? max(0, (int) $match[2] - $whole[$match[1]] - 1) : intdiv((int) $match[2], 2);
        $column['type'] = "{$match[1]}({$number})";
    }

    return $column;
}

/**
 * Compares every table of the current schema that Laravel can be asked about.
 *
 * @return int How many tables were compared.
 */
function expectListedAsLaravelDoes(Connection $connection): int
{
    $schema = $connection->getSchemaBuilder();
    $prefix = $connection->getTablePrefix();
    $listing = new TableListing($connection);
    $compared = 0;
    // Only MariaDB 12 allows this.
    $shared = $schema->getConnection() instanceof MySqlConnection
        && ! str_contains($connection->getSchemaGrammar()->compileForeignKeys(null, 'phema'), 'rc.table_name')
        ? array_column($connection->select('select constraint_name as name from information_schema.referential_constraints '
            .'where constraint_schema = database() group by constraint_name having count(*) > 1'), 'name')
        : [];
    $byName = fn (array $keys): array => collect($keys)->whereNotIn('name', $shared)->sortBy('name')->values()->all();

    foreach ($schema->getTables($schema->getCurrentSchemaName()) as $table) {
        $name = substr($table['name'], strlen($prefix));

        // Laravel reads these as other names, and so does not report them.
        if (! str_starts_with($table['name'], $prefix) || strpbrk($name, ".'\\") !== false) {
            continue;
        }

        $columns = $schema->getColumns($name);

        if ($connection->getDriverName() === 'sqlsrv') {
            $columns = array_map(asDeclaredOnSqlServer(...), $columns);
        }

        expect([$name, $listing->columns($name)])->toBe([$name, $columns])
            ->and([$name, $byName($listing->foreignKeys($name))])->toBe([$name, $byName($schema->getForeignKeys($name))]);
        $compared++;
    }

    return $compared;
}

foreach ($plan->run as $engine) {
    $fixtures = [
        ...glob(dirname(__DIR__)."/Fixtures/{$engine}/*.sql") ?: [],
        ...glob(dirname(__DIR__)."/Fixtures/{$engine}/problems/*.sql") ?: [],
    ];

    foreach ($fixtures as $fixture) {
        $name = basename(dirname($fixture)).'/'.basename($fixture);

        it("lists {$engine} {$name} as Laravel does", function () use ($engine, $fixture) {
            withListed($engine, (string) file_get_contents($fixture), function (Connection $connection): void {
                // Some fixtures hold no table at all.
                expect(expectListedAsLaravelDoes($connection))->toBeGreaterThanOrEqual(0);
            });
        });
    }
}

foreach (array_intersect($plan->run, ['mysql', 'mariadb']) as $engine) {
    it("lists prefixed, quoted and composite {$engine} tables", function () use ($engine) {
        $ddl = <<<'SQL'
            create table p_unrelated (id int);
            create table `p_Pairs` (`A` int, `b c` int, `select` varchar(20) default 'x', primary key (`A`, `b c`));
            create table p_folded (ID int, Name varchar(20) collate utf8mb4_bin comment 'a comment', j json,
                base int, total int generated always as (base * 2) stored, v int as (base + 1) virtual, `say "hi"` int, other int,
                constraint p_folded_pair foreign key (ID, other) references `p_Pairs` (`A`, `b c`),
                constraint `p_folded second` foreign key (other, ID) references `p_Pairs` (`A`, `b c`) on update cascade);
            create table `p_ümlaut` (id int auto_increment primary key, again int, foreign key (again) references `p_ümlaut` (id));
            create table `p_back``tick` (`c``d` json, plain longtext);
            create table plain (id int primary key);
            SQL;

        withListed($engine, $ddl, function (Connection $connection): void {
            expect(expectListedAsLaravelDoes($connection))->toBe(5);
        }, ['prefix' => 'p_']);
    });

    it("keeps {$engine} tables apart whose names differ only in case", function () use ($engine) {
        $ddl = <<<'SQL'
            create table parent (id int primary key);
            create table Twin (a int, j json, b int, constraint upper_parent foreign key (a) references parent (id) on delete cascade);
            create table twin (c longtext, d int, e json, constraint lower_parent foreign key (d) references parent (id));
            SQL;

        withListed($engine, 'select 1', function (Connection $connection) use ($ddl): void {
            // A server that ignores case in table names holds no two that differ only in it.
            if ($connection->scalar('select concat(@@lower_case_table_names)') !== '0') {
                expect(fn () => Ddl::run($connection, $ddl))->toThrow(PDOException::class, 'already exists');

                return;
            }

            Ddl::run($connection, $ddl);
            expect(expectListedAsLaravelDoes($connection))->toBe(3);
        });
    });

    // Laravel takes rows as objects or arrays, so an application may ask PDO for either.
    it("dumps the same {$engine} file whatever the application's fetch mode", function (int $mode) use ($engine) {
        $ddl = <<<'SQL'
            create table parent (id int primary key);
            create table child (parent_id int, j json, foreign key (parent_id) references parent (id));
            SQL;

        withListed($engine, $ddl, function (Connection $connection, TestDatabase $database) use ($mode): void {
            $expected = dumpListed($database);
            Event::listen(StatementPrepared::class, fn (StatementPrepared $event) => $event->statement->setFetchMode($mode));

            expect($expected[0])->toBe(0)
                ->and(dumpListed($database))->toBe($expected);
        });
    })->with(['associative' => PDO::FETCH_ASSOC, 'named' => PDO::FETCH_NAMED]);

    it("calls the same {$engine} columns JSON as Laravel does", function () use ($engine) {
        // Only MariaDB shows checks by table, and takes a column check for any column.
        $ddl = <<<'SQL'
            create table t (a json, B longtext check (json_valid(b)), `c``d` json, `ümlaut` json, plain longtext,
                short text, other longtext check (json_valid(other) and other <> ''));
            create table u (a longtext, b longtext, constraint whole check (json_valid(a)));
            SQL;

        withListed($engine, $ddl, function (Connection $connection): void {
            expect(expectListedAsLaravelDoes($connection))->toBe(2);
        });
    });

    // 16 names of 60 two-byte letters are far beyond the default of 1024.
    it("reads every column of a long {$engine} key, whatever group_concat_max_len", function (int $length) use ($engine) {
        $columns = array_map(fn (int $i): string => "c{$i}_".str_repeat('ü', 58), range(1, 16));
        $list = '`'.implode('`, `', $columns).'`';
        $declared = '`'.implode('` int, `', $columns).'` int';
        $ddl = "create table parent ({$declared}, primary key ({$list}));"
            ."create table child ({$declared}, constraint child_parent foreign key ({$list}) references parent ({$list}));";

        withListed($engine, $ddl, function (Connection $connection) use ($columns, $length): void {
            $connection->statement("set session group_concat_max_len = {$length}");
            $key = (new TableListing($connection))->foreignKeys('child')[0];

            expect($key['columns'])->toBe($columns)
                ->and($key['foreign_columns'])->toBe($columns);
        });
    })->with(['the default' => 1024, 'almost nothing' => 5]);
}

if (in_array('sqlite', $plan->run, true)) {
    it('lists SQLite keys without a name or columns as Laravel does', function (int $mode) {
        $ddl = <<<'SQL'
            create table p_parent (a integer, b integer, primary key (a, b));
            create table p_child (x integer, y integer, z integer references p_parent on delete cascade,
                foreign key (x, y) references p_parent (a, b) on update set null,
                foreign key (x, y) references p_parent, foreign key (y) references nowhere (id));
            SQL;

        withListed('sqlite', $ddl, function (Connection $connection) use ($mode): void {
            Event::listen(StatementPrepared::class, fn (StatementPrepared $event) => $event->statement->setFetchMode($mode));

            expect(expectListedAsLaravelDoes($connection))->toBe(2);
        }, ['prefix' => 'p_']);
    })->with(['objects' => PDO::FETCH_OBJ, 'arrays' => PDO::FETCH_ASSOC]);
}

foreach ($plan->run as $engine) {
    it("reads {$engine} key columns whose names hold commas", function () use ($engine) {
        $ddl = <<<'SQL'
            create table parent ("x,y" int, z int, primary key ("x,y", z));
            create table child ("a,b" int, d int, constraint child_parent foreign key ("a,b", d) references parent ("x,y", z));
            SQL;

        withListed($engine, in_array($engine, ['mysql', 'mariadb'], true) ? str_replace('"', '`', $ddl) : $ddl, function (Connection $connection): void {
            $key = (new TableListing($connection))->foreignKeys('child')[0];

            expect($key['columns'])->toBe(['a,b', 'd'])
                ->and($key['foreign_columns'])->toBe(['x,y', 'z']);
        });
    });
}

foreach (array_intersect($plan->run, ['mariadb']) as $engine) {
    // Servers before 12.1 refuse the second key, which is then all this shows.
    it('keeps MariaDB keys of one name apart, whatever the installed Laravel does', function () use ($engine) {
        $ddl = <<<'SQL'
            create table parent (id int primary key);
            create table a (x int, constraint same foreign key (x) references parent (id));
            create table b (y int, constraint same foreign key (y) references parent (id) on delete cascade);
            SQL;

        withListed($engine, 'select 1', function (Connection $connection) use ($engine, $ddl): void {
            if (version_compare($connection->getServerVersion(), '12.1', '<')) {
                expect(fn () => Ddl::run($connection, $ddl))->toThrow(PDOException::class);

                return;
            }

            Ddl::run($connection, $ddl);
            $listing = new TableListing($connection);

            expect(array_column($listing->foreignKeys('a'), 'columns'))->toBe([['x']])
                ->and(array_column($listing->foreignKeys('b'), 'columns'))->toBe([['y']])
                ->and(expectListedAsLaravelDoes($connection))->toBe(3);

            // It takes databases of the same names, so it comes last.
            $files = RoundTrip::of($engine, $ddl)['files'];

            expect($files[1])->toBe($files[0])
                ->and(substr_count($files[0], "], 'same')->references("))->toBe(2);
        });
    });
}

foreach (array_intersect($plan->run, ['mariadb']) as $engine) {
    // The catalog takes "a" and "á" for one name. Laravel then mixes their keys itself, so it is no measure here.
    it('keeps the MariaDB keys of tables apart whose names the catalog takes for one', function () use ($engine) {
        $ddl = <<<'SQL'
            create table parent (id int primary key);
            create table `a` (c int, constraint same foreign key (c) references parent (id));
            create table `á` (d int, constraint same foreign key (d) references parent (id));
            SQL;

        withListed($engine, 'select 1', function (Connection $connection) use ($engine, $ddl): void {
            if (version_compare($connection->getServerVersion(), '12.1', '<')) {
                expect(fn () => Ddl::run($connection, $ddl))->toThrow(PDOException::class);

                return;
            }

            Ddl::run($connection, $ddl);
            $listing = new TableListing($connection);

            expect(array_column($listing->foreignKeys('a'), 'columns'))->toBe([['c']])
                ->and(array_column($listing->foreignKeys('á'), 'columns'))->toBe([['d']]);

            // It takes databases of the same names, so it comes last.
            $files = RoundTrip::of($engine, $ddl)['files'];

            expect($files[1])->toBe($files[0]);
        });
    });
}

if (in_array('sqlite', $plan->run, true)) {
    // PDO then gives NULL for the empty name of a column that a key does not name.
    it('dumps an SQLite key without target columns where PDO turns empty strings into NULL', function () {
        withListed('sqlite', 'create table t (id integer primary key autoincrement, up integer references t)', function (Connection $connection, TestDatabase $database): void {
            $expected = dumpListed($database);
            $connection->getPdo()->setAttribute(PDO::ATTR_ORACLE_NULLS, PDO::NULL_EMPTY_STRING);

            expect($expected[0])->toBe(0)
                ->and(dumpListed($database))->toBe($expected);
        });
    });
}

if (in_array('pgsql', $plan->run, true)) {
    it('lists prefixed, quoted and composite PostgreSQL tables of the current schema only', function () {
        $ddl = <<<'SQL'
            create schema other;
            create table other."p_Pairs" (elsewhere int primary key);
            create table other.p_folded (there int constraint p_folded_other references other."p_Pairs");
            create table p_unrelated (id int);
            create table "p_Pairs" ("A" int, "b c" int, "select" text default 'x', primary key ("A", "b c"));
            create table p_folded (ID int, Name varchar(20) collate "C",
                total int generated always as (ID * 2) stored, "say ""hi""" int,
                constraint p_folded_pair foreign key (total, ID) references "p_Pairs" ("A", "b c"),
                constraint "p_folded second" foreign key (ID, total) references "p_Pairs" ("A", "b c") on delete cascade,
                constraint p_folded_other foreign key (ID) references other."p_Pairs" (elsewhere));
            comment on column p_folded.name is 'a comment';
            create table "p_ümlaut" (id serial primary key, again int references "p_ümlaut");
            create table p_events (id int, at date) partition by range (at);
            create table p_events_1 partition of p_events for values from ('2026-01-01') to ('2027-01-01');
            create table p_bare ();
            create table plain (id int);
            SQL;

        withListed('pgsql', $ddl, function (Connection $connection): void {
            expect(expectListedAsLaravelDoes($connection))->toBe(7);
        }, ['prefix' => 'p_', 'search_path' => 'public,other']);
    });
}

/**
 * Runs phema:dump into a file of its own.
 *
 * @return array{int, ?string} The exit code, and the file if one was written.
 */
function dumpListed(TestDatabase $database): array
{
    config(['phema.schema_file' => $path = sys_get_temp_dir().'/phema-'.bin2hex(random_bytes(6)).'.php']);

    try {
        $exit = Artisan::call('phema:dump', ['--database' => $database->connection]);

        return [$exit, is_file($path) ? (string) file_get_contents($path) : null];
    } finally {
        @unlink($path);
    }
}

/**
 * What one dump of this many tables sends. SHOW CREATE TABLE goes past
 * Laravel's query log, so the server is asked how many it got.
 *
 * @return array{list<string>, int} The logged queries, and the SHOW CREATE TABLE count.
 */
function dumpQueries(string $engine, int $tables): array
{
    $ddl = '';

    foreach (range(1, $tables) as $i) {
        $ddl .= match ($engine) {
            'pgsql' => "create table t{$i} (id serial primary key, up int references t1, name varchar(20) default 'x');",
            'sqlsrv' => "create table t{$i} (id int identity primary key, up int references t1, name nvarchar(20) default 'x');",
            default => "create table t{$i} (id int auto_increment primary key, up int, name varchar(20) default 'x', foreign key (up) references t1 (id));",
        };
    }

    $sent = [];
    $definitions = 0;

    withListed($engine, $ddl, function (Connection $connection, TestDatabase $database) use ($engine, &$sent, &$definitions): void {
        $shown = function () use ($connection, $engine): int {
            $count = in_array($engine, ['pgsql', 'sqlsrv'], true) ? 0 : data_get($connection->selectOne("show session status like 'Com_show_create_table'"), 'Value');

            return is_numeric($count) ? (int) $count : throw new RuntimeException('The server tells no count.');
        };
        $before = $shown();
        $connection->enableQueryLog();

        expect(dumpListed($database)[0])->toBe(0);

        $sent = array_column($connection->getQueryLog(), 'query');
        $definitions = $shown() - $before;
    });

    return [$sent, $definitions];
}

// SQLite, which has no network to cross, is asked table by table.
foreach (array_diff($plan->run, ['sqlite']) as $engine) {
    it("sends as many {$engine} queries for many tables as for one, and none twice", function () use ($engine) {
        [$many, $definitions] = dumpQueries($engine, 12);
        // Each method of the inspector sets and restores the session, which costs the same whatever the size.
        $catalog = array_filter($many, fn (string $query): bool => preg_match('/^(set |select @@session|select set_config|select current_setting|select cast\(sessionproperty)/', $query) !== 1);

        expect($many)->toHaveCount(count(dumpQueries($engine, 1)[0]))
            ->and(array_values(array_diff_key($catalog, array_unique($catalog))))->toBe([])
            ->and($definitions)->toBe(in_array($engine, ['pgsql', 'sqlsrv'], true) ? 0 : 12);
    });

    it("reads a {$engine} database anew for every dump", function () use ($engine) {
        $key = match ($engine) {
            'pgsql' => 'id serial primary key',
            'sqlsrv' => 'id int identity primary key',
            default => 'id int auto_increment primary key',
        };

        // SQL Server's default is a constraint, which is replaced, and its varchar is a problem.
        [$default, $change, $text] = $engine === 'sqlsrv'
            ? ['constraint df_a default 1', 'drop constraint df_a; alter table t add constraint df_a default 2 for a', 'nvarchar(10)']
            : ['default 1', 'alter a set default 2', 'varchar(10)'];

        withListed($engine, "create table parent ({$key}); create table t (a int {$default}, b int);", function (Connection $connection, TestDatabase $database) use ($change, $text): void {
            [$exit, $first] = dumpListed($database);

            // Everything a dump reads: tables, columns, defaults, indexes, keys, and what stops it.
            Ddl::run($connection, "alter table t {$change}; alter table t add c {$text}; "
                .'create index t_b on t (b); alter table t add constraint t_parent foreign key (b) references parent (id); '
                .'create table added (id int)');
            [, $second] = dumpListed($database);
            Ddl::run($connection, 'create view seen as select 1 as x');
            [$third] = dumpListed($database);

            expect($exit)->toBe(0)
                ->and($first)->not->toContain('added', 't_b', 't_parent', "'c'")
                ->and($second)->toContain('added', 't_b', 't_parent', "'c'")
                ->and($second)->toMatch("/'a'[^;]*default\\('?2'?\\)/")
                ->and($third)->toBe(1);
        });
    });
}
