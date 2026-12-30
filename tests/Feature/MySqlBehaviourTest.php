<?php

declare(strict_types=1);

use Illuminate\Database\MySqlConnection;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\MySql;

/*
 * A server can describe two columns alike and still treat them differently, so
 * the same rows go into both databases.
 */

/**
 * @return list<array<string, ?string>> Every value as its bytes.
 */
function mySqlRows(MySqlConnection $connection): array
{
    $columns = array_column(array_map(
        fn (mixed $column): array => (array) $column,
        $connection->select('select column_name as name from information_schema.columns where table_schema = database() and table_name = ? order by ordinal_position', ['t']),
    ), 'name');
    $hex = implode(', ', array_map(
        fn (mixed $name): string => 'hex(`'.(is_string($name) ? $name : '').'`) as `'.(is_string($name) ? $name : '').'`',
        $columns,
    ));
    $rows = [];

    foreach ($connection->getPdo()->query("select {$hex} from t order by id") ?: [] as $row) {
        $values = [];

        foreach (is_array($row) ? $row : [] as $key => $value) {
            $values[(string) $key] = is_string($value) ? $value : null;
        }

        $rows[] = $values;
    }

    return $rows;
}

foreach (MySql::variants() as $variant) {
    test("{$variant}: the same rows come out of the loaded database", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $a->statement(<<<'SQL'
                create table t (
                    id int auto_increment primary key,
                    model varchar(100) default 'App\\Models\\User',
                    control varchar(20) default 'a\tb\r\n\0z',
                    emoji varchar(10) default '😀?',
                    needed varchar(10) not null default 'né',
                    accented varchar(30) default (concat('é', 'x\'\\')),
                    computed varchar(30) as (concat(needed, 'ü')) stored,
                    negated int default (-(1)),
                    sum_of int default (1 + 1),
                    price decimal(8,2) default 1.5,
                    ratio double default 1e20,
                    enabled boolean default true,
                    wide boolean default 42,
                    choice enum('a\nb', 'é', 'c,d') default 'a\nb',
                    many set('x', 'quote''y') default 'x,quote''y',
                    dated date default '2020-01-02',
                    timed datetime(3) default '2020-01-02 03:04:05.006',
                    missing varchar(10),
                    empty_string varchar(10) not null default ''
                )
                SQL);

            MySql::roundTrip($a, $b);

            foreach ([$a, $b] as $connection) {
                $connection->statement('insert into t () values ()');
                $connection->statement("insert into t (needed, missing) values ('other', 'x')");
            }

            expect(mySqlRows($b))->toBe(mySqlRows($a))->toHaveCount(2);
        });
    });
}

foreach (Engines::only('mysql', 'mariadb')->skip as $engine => $reason) {
    test("{$engine}: behaviour tests")->skip($reason);
}
