<?php

declare(strict_types=1);

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Phema\Read\MySqlInspector;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\MySql;
use Phema\Tests\Support\Printed;

/*
 * What the server shows depends on who asks, and how.
 */

/**
 * Runs the test as a new user that has only what is granted.
 *
 * @param  list<string>  $grants  Each as "privileges on table".
 * @param  Closure(MySqlConnection): void  $test
 */
function asMySqlUser(MySqlConnection $owner, array $grants, Closure $test): void
{
    $database = $owner->getDatabaseName();
    $user = 'ro_'.$database;
    $name = 'phema_restricted';

    $owner->statement("drop user if exists '{$user}'");

    try {
        $owner->statement("create user '{$user}' identified by 'phema'");

        foreach ($grants as $grant) {
            [$privileges, $table] = explode(' on ', $grant);
            $owner->getPdo()->exec("grant {$privileges} on `{$database}`.{$table} to '{$user}'");
        }

        config(["database.connections.{$name}" => [...(array) $owner->getConfig(), 'name' => $name, 'username' => $user, 'password' => 'phema']]);
        DB::purge($name);
        $test(MySql::connection($name));
    } finally {
        DB::purge($name);
        $owner->statement("drop user if exists '{$user}'");
    }
}

foreach (MySql::variants() as $variant) {
    test("{$variant}: throws rather than lose what a user's privileges hide", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->statement('create table p (id int primary key)');
            // Without a primary or unique key, only the definition tells.
            $a->statement('create table c (a int, constraint owner foreign key (a) references p (id))');

            asMySqlUser($a, ['select on *'], function (MySqlConnection $reader) use ($a) {
                if ($a->isMaria()) {
                    expect(fn () => (new MySqlInspector)->problems($reader))->toThrow(RuntimeException::class, 'REFERENCES or SHOW VIEW');
                } else {
                    expect((new MySqlInspector)->problems($reader))->toBe([]);
                }
            });

            asMySqlUser($a, ['select, references on *'], function (MySqlConnection $reader) {
                expect((new MySqlInspector)->problems($reader))->toBe([])
                    ->and(MySql::read($reader)->tables[0]->foreignKeys)->toHaveCount(1);
            });

            asMySqlUser($a, ['select(id) on p', 'select(a) on c'], function (MySqlConnection $reader) {
                expect(fn () => (new MySqlInspector)->problems($reader))->toThrow(QueryException::class);
            });
        });
    });

    test("{$variant}: knows what the charset \"utf8\" stands for", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->statement('create table wide (id int) default character set utf8mb4 collate utf8mb4_unicode_ci');

            expect((new MySqlInspector)->tableFacts($a)['wide'])->toHaveKey('collation', 'utf8mb4_unicode_ci');
        }, ['charset' => 'utf8', 'collation' => null]);

        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->statement('create table narrow (id int) default character set utf8mb3 collate utf8mb3_unicode_ci');

            expect((new MySqlInspector)->tableFacts($a)['narrow'])->toHaveKey('collation', null);
        }, ['charset' => 'utf8', 'collation' => 'utf8_unicode_ci']);
    });

    test("{$variant}: reads and loads the same whatever the connection's charset", function (string $charset, string $collation) use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) use ($charset) {
            $a->statement("set names 'utf8mb4'");
            $a->statement(<<<'SQL'
                create table `tàble` (
                    `é` varchar(10) default '😀é' comment 'é ☃',
                    choice enum('é', 'ü') default 'é',
                    drawn varchar(10) default (concat('é', 'x'))
                ) default character set utf8mb4 collate utf8mb4_unicode_ci comment 'é ☃'
                SQL);
            $a->statement("set names '{$charset}'");

            MySql::roundTrip($a, $b);

            foreach ([$a, $b] as $connection) {
                expect($connection->scalar('select @@session.character_set_results'))->toBeIn([$charset, "{$charset}mb3"]);
                $connection->statement("set names 'utf8mb4'");
            }

            MySql::assertLoadedAs($a, $b);
        }, ['charset' => $charset, 'collation' => $collation]);
    })->with([['utf8', 'utf8_unicode_ci'], ['latin1', 'latin1_swedish_ci']]);

    test("{$variant}: names the collation of every table when the config says only \"utf8\"", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->statement('create table plain (id int) default character set utf8mb3');

            expect((new MySqlInspector)->tableFacts($a)['plain']['collation'] ?? null)->toStartWith('utf8mb3_');
        }, ['charset' => 'utf8', 'collation' => null]);
    });

    test("{$variant}: reads the same under a sql_mode that changes the quoting, and restores it", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $maria = $a->isMaria();
            $a->statement('create table t (id int, doubled int as (id * 2), body text, payload json, fulltext key words (body)'
                .($maria ? '' : ' with parser ngram').')');

            expect(Printed::problems(MySql::translate($a)))->toBe($maria ? [] : ['index:t.words'])
                ->and((new MySqlInspector)->columnFacts($a)['t']['doubled']['generated'] ?? '')->toContain('`id`')
                ->and($a->scalar('select @@session.sql_mode'))->toContain('ANSI_QUOTES');
        }, ['modes' => ['ANSI_QUOTES', 'STRICT_TRANS_TABLES']]);
    });

    test("{$variant}: prints a zero date as found where the sql_mode allows it", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $a->statement("create table t (zero date default '0000-00-00', part datetime default '2020-00-10 00:00:00')");

            [$file] = MySql::roundTrip($a, $b);

            expect($file)->toContain("->default('0000-00-00')", "->default('2020-00-10 00:00:00')");
            MySql::assertLoadedAs($a, $b);
        }, ['modes' => ['NO_ENGINE_SUBSTITUTION']]);
    });

    test("{$variant}: takes a longtext with a check on the table for no JSON", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->statement('create table t (c longtext character set utf8mb4 collate utf8mb4_bin, constraint valid check (json_valid(c)))');

            expect(MySql::read($a)->tables[0]->columns[0]->type)->toBe('longtext')
                ->and(Printed::problems(MySql::translate($a)))->toBe(['check:t.valid']);
        });
    });

    test("{$variant}: compares the options with a comma separated engine setting", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->statement('create table both_of (id int) stats_persistent=1 stats_auto_recalc=0');
            $a->statement('create table neither (id int)');

            expect(Printed::problems(MySql::translate($a)))
                ->toBe(['option:neither.stats_auto_recalc', 'option:neither.stats_persistent']);
        }, ['engine' => 'InnoDB STATS_PERSISTENT=1, STATS_AUTO_RECALC=0']);
    });

    test("{$variant}: keeps what another database has to itself, also one that differs only in case", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $a->statement('create table p (id int primary key)');
            $a->statement('create table c (id int, spot point not null, key k (id))');
            $a->statement('create table parted (id int)');
            $b->statement('create table p (id int primary key)');
            $srid = $b->isMaria() ? 'ref_system_id=4326' : 'srid 4326';
            $b->statement("create table c (id int, spot point {$srid} not null, key k (id desc), constraint f foreign key (id) references p (id))");
            $b->statement('create table parted (id int) partition by hash (id) partitions 2');

            $shouting = strtoupper($a->getDatabaseName());
            // A server that folds names holds no two databases that differ only in case.
            $folded = $a->scalar('select concat(@@lower_case_table_names)') !== '0';

            if ($folded) {
                expect(fn () => $a->statement("create database `{$shouting}`"))->toThrow(QueryException::class, 'database exists');
            } else {
                $a->statement("create database `{$shouting}`");
            }

            try {
                if (! $folded) {
                    $a->statement("create table `{$shouting}`.c (id int)");
                    $a->statement("create trigger `{$shouting}`.other before insert on `{$shouting}`.c for each row set @x = 1");
                    $a->statement("create function `{$shouting}`.answer() returns int deterministic return 1");
                }

                expect(Printed::problems(MySql::translate($a)))->toBe([])
                    ->and(MySql::read($a)->tables[0]->foreignKeys)->toBe([])
                    ->and(MySql::read($a)->tables[0]->columns[1]->srid)->toBeNull();
            } finally {
                if (! $folded) {
                    $a->statement("drop database `{$shouting}`");
                }
            }
        });
    });

    test("{$variant}: names a generated primary key that the server hides", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            if ($a->isMaria()) {
                // MariaDB generates none.
                expect((new MySqlInspector)->problems($a))->toBe([]);

                return;
            }

            $a->statement('set session sql_generate_invisible_primary_key = on');
            $a->statement('create table keyless (a int)');
            $a->statement('set session show_gipk_in_create_table_and_information_schema = off');

            expect(Printed::problems(MySql::translate($a)))->toBe(['primary:keyless'])
                ->and($a->scalar('select @@session.show_gipk_in_create_table_and_information_schema'))->toEqual(0);
        });
    });
}

foreach (Engines::only('mysql', 'mariadb')->skip as $engine => $reason) {
    test("{$engine}: session tests")->skip($reason);
}
