<?php

declare(strict_types=1);

use Illuminate\Database\MySqlConnection;
use Phema\Model\Index;
use Phema\Read\MySqlInspector;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\MySql;
use Phema\Tests\Support\Printed;

/**
 * @return list<string> The keys of every problem of the database, sorted.
 */
function mySqlProblems(MySqlConnection $connection): array
{
    return Printed::problems(MySql::translate($connection));
}

/**
 * @return array<string, Index> Of one table, by name.
 */
function mySqlIndexes(MySqlConnection $connection, string $table): array
{
    $indexes = [];

    foreach ((new MySqlInspector)->indexes($connection)[$table] ?? [] as $index) {
        $indexes[$index->name] = $index;
    }

    return $indexes;
}

foreach (MySql::variants() as $variant) {
    test("{$variant}: returns the indexes the builder can create and names the others", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $maria = $a->isMaria();
            $hidden = $maria ? 'ignored' : 'invisible';
            $a->statement(<<<SQL
                create table indexed (
                    id int not null,
                    Title varchar(100) not null,
                    dt datetime not null,
                    body text not null,
                    spot point not null,
                    primary key (id),
                    unique key Title_Unique (Title),
                    key dt_index (dt),
                    fulltext key body_fulltext (body),
                    spatial key spot_spatial (spot),
                    key title_prefix (Title(16)),
                    key hidden (dt) {$hidden}
                )
                SQL);
            $a->statement('create table cache (id int not null, a int, b int, key hashed (a), key tree (b) using btree) engine=memory');

            $indexes = mySqlIndexes($a, 'indexed');

            expect(array_map(fn (Index $index): string => $index->kind, $indexes))->toEqual([
                'primary' => 'primary',
                'Title_Unique' => 'unique',
                'dt_index' => 'index',
                'body_fulltext' => 'fulltext',
                'spot_spatial' => 'spatial',
            ])
                ->and($indexes['Title_Unique']->columns)->toBe(['Title'])
                ->and($indexes['dt_index']->algorithm)->toBeNull()
                ->and(mySqlIndexes($a, 'cache')['hashed']->algorithm)->toBeNull()
                ->and(mySqlIndexes($a, 'cache')['tree']->algorithm)->toBe('btree')
                ->and(mySqlProblems($a))->toBe(['index:indexed.hidden', 'index:indexed.title_prefix']);
        });
    });

    test("{$variant}: names a descending index where the server keeps the direction", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->statement('create table events (id int not null, dt datetime, primary key (id desc), key dt_desc (dt desc, id desc))');

            // MariaDB ignores the direction before 10.8.
            $kept = ! $a->isMaria() || MySql::atLeast($a, '10.8');

            expect(mySqlProblems($a))->toBe($kept ? ['index:events.dt_desc', 'primary:events'] : []);
        });
    });

    test("{$variant}: names every object and table feature it cannot describe", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $maria = $a->isMaria();
            $a->statement('create table ordinary (id int primary key)');
            $a->statement('create table options (id int primary key) row_format=compact stats_persistent=1');
            $a->statement("create table noted (id int primary key, zero int comment '0')");
            $a->statement('create table checked (id int, amount int check (amount > 0), constraint positive check (id > 0))');
            $a->statement('create table parted (id int primary key) partition by hash(id) partitions 2');
            $a->statement('create view report as select id from ordinary');
            $a->statement('create trigger audit before insert on ordinary for each row set @x = 1');
            $a->statement('create function answer() returns int deterministic return 1');
            $a->statement('create procedure work() select 1');
            $a->statement('create event nightly on schedule every 1 day do select 1');

            $expected = [
                'check:checked.'.($maria ? 'amount' : 'checked_chk_1'),
                'check:checked.positive',
                'column:noted.zero',
                'event:nightly',
                'function:answer',
                'option:options.row_format',
                'option:options.stats_persistent',
                'partition:parted',
                'procedure:work',
                'trigger:ordinary.audit',
                'view:report',
            ];

            if ($maria) {
                $a->statement('create sequence counter');
                $a->statement('create table versioned (id int primary key, live int without system versioning) with system versioning');
                $a->statement('create table periods (id int, s date, e date, period for p(s, e))');
                array_push($expected, 'check:periods.p', 'column:versioned.live', 'option:versioned.system_versioning', 'sequence:counter');
            } else {
                $a->statement('create table functional (name varchar(20), key lowered ((lower(name))))');
                $a->statement('create table secondary (a int not secondary, b int secondary_engine_attribute \'{"k": 1}\')');
                array_push($expected, 'column:secondary.a', 'column:secondary.b', 'index:functional.lowered');
            }

            sort($expected);

            expect(mySqlProblems($a))->toBe($expected);
        });
    });

    test("{$variant}: says what a period check takes with it", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            if (! $a->isMaria()) {
                $a->statement('create table stays (id int, s date, e date, constraint p check (s < e))');
                expect((new MySqlInspector)->problems($a)[0]->reason)->toBe('check constraints are not supported');

                return;
            }

            $a->statement('create table stays (id int, s date, e date, period for p(s, e), unique (id, p without overlaps))');
            $a->statement('create table plain (s date, e date, period for q(s, e))');
            $a->statement('create table checked (s date, e date, constraint r check (s < e))');

            $reasons = [];

            foreach ((new MySqlInspector)->problems($a) as $problem) {
                $reasons[$problem->key()] = $problem->reason;
            }

            expect($reasons)->toEqual([
                'check:stays.p' => 'is a period, which is not supported; without it the unique keys of the table lose WITHOUT OVERLAPS',
                'check:plain.q' => 'is a period, which is not supported',
                'check:checked.r' => 'check constraints are not supported',
            ]);
        });
    });

    test("{$variant}: keeps only the table options that differ from what loading produces", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->statement('create table ordinary (id int primary key) collate utf8mb4_unicode_ci');
            $a->statement("create table other (id int primary key) engine=myisam collate=latin1_bin comment='it''s \\\\ here'");

            $facts = (new MySqlInspector)->tableFacts($a);

            expect($facts['ordinary'])->toEqual(['comment' => '', 'engine' => null, 'collation' => null])
                ->and($facts['other'])->toEqual(['comment' => 'it\'s \\ here', 'engine' => 'MyISAM', 'collation' => 'latin1_bin']);
        });
    });

    test("{$variant}: compares with the connection's collation, else the charset's", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->statement('create table plain (id int) default character set utf8mb4');
            $a->statement('create table unicode (id int) collate utf8mb4_unicode_ci');

            $facts = (new MySqlInspector)->tableFacts($a);

            expect($facts['plain']['collation'] ?? null)->toBeNull()
                ->and($facts['unicode']['collation'] ?? null)->toBe('utf8mb4_unicode_ci');
        }, ['collation' => null]);
    });

    test("{$variant}: accepts the options of the connection's engine setting and nothing else", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->statement('create table written (id int primary key) row_format=dynamic');
            $a->statement('create table silent (id int primary key)');
            $a->statement('create table compact (id int primary key) row_format=compact');
            $a->statement('create table elsewhere (id int primary key) engine=myisam');

            expect(mySqlProblems($a))->toBe(['option:compact.row_format']);
        }, ['engine' => 'InnoDB ROW_FORMAT=DYNAMIC']);
    });

    test("{$variant}: reads one database and only the prefixed tables", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $a->statement('create table pre_posts (id int primary key, title varchar(20) default "a", key k (title))');
            $a->statement('create table other (id int primary key, n int, key k (n desc))');
            $a->statement('create trigger skipped before insert on other for each row set @x = 1');
            $b->statement('create table pre_posts (id int primary key, elsewhere int check (elsewhere > 0))');
            $b->statement('create view report as select 1');

            $prefixed = MySql::onPrefix($a, 'pre_');
            $inspector = new MySqlInspector;

            expect(array_keys($inspector->columnFacts($prefixed)))->toBe(['posts'])
                ->and(array_keys($inspector->columnFacts($prefixed)['posts']))->toBe(['id', 'title'])
                ->and(array_keys($inspector->tableFacts($prefixed)))->toBe(['posts'])
                ->and(array_keys($inspector->indexes($prefixed)))->toBe(['posts'])
                ->and($inspector->problems($prefixed))->toBe([]);
        });
    });

    test("{$variant}: never takes the catalog's \"?\" for the character it replaced", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $a->statement(<<<'SQL'
                create table marks (
                    choice enum('a','😀'),
                    drawn varchar(20) default (concat('😀', 'x')),
                    computed varchar(20) generated always as (concat('😀', 'y')) virtual,
                    asked varchar(20) default (concat('?', 'z'))
                )
                SQL);

            $translation = MySql::translate($a);
            $problems = Printed::problems($translation);

            // Only MariaDB may be unable to show an expression; what it does show must be exact.
            expect($problems)->toContain('column:marks.choice');
            expect($problems)->not->toContain('column:marks.asked');

            if (! $a->isMaria()) {
                expect($problems)->toBe(['column:marks.choice']);
            }

            foreach (MySql::read($a)->tables[0]->columns as $column) {
                $expression = $column->generated ?? ($column->defaultIsExpression ? $column->default : null);

                if ($expression !== null && $column->name !== 'asked' && ! in_array("column:marks.{$column->name}", $problems, true)) {
                    expect($expression)->toContain('😀');
                }
            }
        });
    });

    test("{$variant}: names a full-text parser and other vector options", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $expected = [];

            if (! $a->isMaria()) {
                $a->statement('create table parsed (body text, fulltext key by_ngram (body) with parser ngram, fulltext key plain (body))');
                $expected[] = 'index:parsed.by_ngram';
            } elseif (MySql::atLeast($a, '11.7')) {
                $a->statement('create table server (v vector(3) not null, vector index by_default (v))');
                $a->statement('create table laravel (v vector(3) not null, vector index same (v) M=6 DISTANCE=cosine)');
                // Only the mariadb driver can create a vector index at all.
                array_push($expected, ...($a->getDriverName() === 'mariadb' ? [] : ['index:laravel.same']), ...['index:server.by_default']);
            }

            expect(mySqlProblems($a))->toBe($expected);
        });
    });
}

foreach (Engines::only('mysql', 'mariadb')->skip as $engine => $reason) {
    test("{$engine}: inspector tests")->skip($reason);
}
