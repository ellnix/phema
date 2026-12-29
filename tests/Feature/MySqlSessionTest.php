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

    test("{$variant}: refuses what the connection's charset cannot carry", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->statement("set names 'utf8mb4'");
            $a->statement("create table t (c varchar(10) default '😀') default character set utf8mb4");
            $a->statement("set names 'utf8mb3'");

            expect(Printed::problems(MySql::translate($a)))->toBe(['column:t.c']);
        }, ['charset' => 'utf8', 'collation' => 'utf8_unicode_ci']);

        MySql::onDatabases($variant, function (MySqlConnection $a) {
            expect(fn () => (new MySqlInspector)->problems($a))->toThrow(RuntimeException::class, 'utf8mb4');
        }, ['charset' => 'latin1', 'collation' => 'latin1_swedish_ci']);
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
            $b->statement('create table p (id int primary key)');
            $b->statement('create table c (id int, spot point not null, key k (id desc), constraint f foreign key (id) references p (id)) ');
            $b->statement('create table parted (id int) partition by hash (id) partitions 2');

            $shouting = strtoupper($a->getDatabaseName());
            $a->statement("create database `{$shouting}`");

            try {
                $a->statement("create table `{$shouting}`.c (id int)");
                $a->statement("create trigger `{$shouting}`.other before insert on `{$shouting}`.c for each row set @x = 1");
                $a->statement("create function `{$shouting}`.answer() returns int deterministic return 1");

                expect(Printed::problems(MySql::translate($a)))->toBe([])
                    ->and(MySql::read($a)->tables[0]->foreignKeys)->toBe([]);
            } finally {
                $a->statement("drop database `{$shouting}`");
            }
        });
    });

    test("{$variant}: throws when the server hides generated primary keys", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            if ($a->isMaria()) {
                // MariaDB generates none.
                expect((new MySqlInspector)->problems($a))->toBe([]);

                return;
            }

            $a->statement('set session show_gipk_in_create_table_and_information_schema = off');

            expect(fn () => (new MySqlInspector)->problems($a))->toThrow(RuntimeException::class, 'show_gipk');
        });
    });
}

foreach (Engines::only('mysql', 'mariadb')->skip as $engine => $reason) {
    test("{$engine}: session tests")->skip($reason);
}
