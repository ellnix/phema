<?php

declare(strict_types=1);

use Illuminate\Database\MySqlConnection;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\MySql;
use Phema\Tests\Support\MySqlSnapshot;

/*
 * A round trip proves no more than its snapshot can see. Each pair differs in
 * one thing the inspector carries or reports, and must compare as different,
 * also after the accepted differences are applied to the first.
 */

/**
 * @return array<string, array{string, string}> Statements are separated by ";;".
 */
function mySqlPairs(): array
{
    $column = fn (string $a, string $b): array => ["create table t (id int, c {$a})", "create table t (id int, c {$b})"];
    $table = fn (string $a, string $b): array => ["create table t (id int, c varchar(10)) {$a}", "create table t (id int, c varchar(10)) {$b}"];
    $key = fn (string $a, string $b): array => [
        "create table t (id int not null, c varchar(100), d int, body text, spot point not null, {$a})",
        "create table t (id int not null, c varchar(100), d int, body text, spot point not null, {$b})",
    ];
    $foreign = fn (string $a, string $b): array => [
        "create table p (id int primary key, other int, unique key (other));;create table t (c int, d int, key (c), key (d), {$a})",
        "create table p (id int primary key, other int, unique key (other));;create table t (c int, d int, key (c), key (d), {$b})",
    ];
    $with = fn (string $a, string $b): array => ["create table t (id int);;{$a}", "create table t (id int);;{$b}"];

    return [
        'type' => $column('int', 'bigint'),
        'length' => $column('varchar(10)', 'varchar(11)'),
        'signedness' => $column('int', 'int unsigned'),
        'tinyint(1)' => $column('tinyint(1)', 'tinyint'),
        'precision' => $column('datetime', 'datetime(3)'),
        'nullability' => $column('int null', 'int not null'),
        'default or none' => $column('varchar(10) not null', "varchar(10) not null default ''"),
        'default value' => $column('int default 1', 'int default 2'),
        'null or the word' => $column('varchar(10) default null', "varchar(10) default 'NULL'"),
        'beyond utf8mb3' => $column("varchar(10) default '😀'", "varchar(10) default '?'"),
        'backslash' => $column("varchar(10) default 'a\\\\b'", "varchar(10) default 'ab'"),
        'literal or expression' => $column("varchar(50) default 'uuid()'", 'varchar(50) default (uuid())'),
        'column on update' => $column('timestamp null', 'timestamp null on update current_timestamp'),
        'auto increment' => ['create table t (id int not null primary key)', 'create table t (id int auto_increment primary key)'],
        'collation' => $column('varchar(10)', 'varchar(10) collate utf8mb4_bin'),
        'charset' => $column('varchar(10)', 'varchar(10) character set latin1'),
        'column comment' => $column('int', "int comment 'x'"),
        'virtual or stored' => $column('int as (id + 1) virtual', 'int as (id + 1) stored'),
        'expression' => $column('int as (id + 1)', 'int as (id + 2)'),
        'generated or plain' => $column('int', 'int as (id + 1)'),
        'invisible column' => $column('int', 'int invisible'),
        'enum values' => $column("enum('a','b')", "enum('b','a')"),
        'set values' => $column("set('a')", "set('a','b')"),
        'column order' => ['create table t (a int, b int)', 'create table t (b int, a int)'],
        'table comment' => $table('', "comment 'x'"),
        'table engine' => $table('', 'engine=myisam'),
        'table collation' => $table('', 'collate utf8mb4_bin'),
        'row format' => $table('', 'row_format=compact'),
        'table option' => $table('', 'stats_persistent=1'),
        'partition' => $table('', 'partition by hash(id) partitions 2'),
        'missing index' => $key('primary key (id)', 'primary key (id), key k (d)'),
        'unique or plain' => $key('key k (d)', 'unique key k (d)'),
        'primary or unique' => $key('primary key (id)', 'unique key k (id)'),
        'index name' => $key('key k (d)', 'key l (d)'),
        'index columns' => $key('key k (id, d)', 'key k (d, id)'),
        'prefix' => $key('key k (c)', 'key k (c(10))'),
        'fulltext' => $key('key k (c)', 'fulltext key k (c)'),
        'spatial or not' => $key('key k (d)', 'spatial key s (spot), key k (d)'),
        'check' => $column('int', 'int check (c > 0)'),
        'table check' => $with('do 1', 'alter table t add constraint positive check (id > 0)'),
        'foreign key' => $foreign('key (c)', 'constraint f foreign key (c) references p (id)'),
        'foreign key name' => $foreign('constraint f foreign key (c) references p (id)', 'constraint g foreign key (c) references p (id)'),
        'foreign key columns' => $foreign('constraint f foreign key (c) references p (id)', 'constraint f foreign key (d) references p (id)'),
        'referenced column' => $foreign('constraint f foreign key (c) references p (id)', 'constraint f foreign key (c) references p (other)'),
        'on delete' => $foreign('constraint f foreign key (c) references p (id)', 'constraint f foreign key (c) references p (id) on delete cascade'),
        'foreign key on update' => $foreign('constraint f foreign key (c) references p (id)', 'constraint f foreign key (c) references p (id) on update set null'),
        'view' => $with('do 1', 'create view v as select id from t'),
        'trigger' => $with('do 1', 'create trigger r before insert on t for each row set @x = 1'),
        'trigger body' => $with('create trigger r before insert on t for each row set @x = 1', 'create trigger r before insert on t for each row set @x = 2'),
        'function' => $with('do 1', 'create function f() returns int deterministic return 1'),
        'procedure' => $with('do 1', 'create procedure w() select 1'),
        'event' => $with('do 1', 'create event e on schedule every 1 day do select 1'),
    ];
}

/**
 * @return array<string, array{string, string}> What only one of the two servers has.
 */
function mySqlServerPairs(MySqlConnection $connection): array
{
    $column = fn (string $a, string $b): array => ["create table t (id int, c {$a})", "create table t (id int, c {$b})"];
    $key = fn (string $a, string $b): array => ["create table t (d int, c varchar(100), {$a})", "create table t (d int, c varchar(100), {$b})"];

    if (! $connection->isMaria()) {
        return [
            'srid' => $column('point srid 4326', 'point srid 3857'),
            'srid 0 or none' => $column('point', 'point srid 0'),
            'secondary' => $column('int', 'int not secondary'),
            'engine attribute' => $column('int', "int secondary_engine_attribute '{}'"),
            'descending' => $key('key k (d)', 'key k (d desc)'),
            'functional index' => $key('key k (c)', 'key k ((lower(c)))'),
            'invisible index' => $key('key k (d)', 'key k (d) invisible'),
            'parser' => [
                'create table t (c text, fulltext key k (c))',
                'create table t (c text, fulltext key k (c) with parser ngram)',
            ],
            'memory index type' => [
                'create table t (d int, key k (d)) engine=memory',
                'create table t (d int, key k (d) using btree) engine=memory',
            ],
        ];
    }

    $pairs = [
        'srid' => $column('point ref_system_id=4326', 'point ref_system_id=3857'),
        'srid or none' => $column('point', 'point ref_system_id=4326'),
        'compressed' => $column('varchar(100)', 'varchar(100) compressed'),
        'json or longtext' => $column('longtext', 'json'),
        'ignored index' => $key('key k (d)', 'key k (d) ignored'),
        'sequence' => ['create table t (id int)', 'create table t (id int);;create sequence s'],
        'system versioning' => ['create table t (id int)', 'create table t (id int) with system versioning'],
        'period' => [
            'create table t (s date not null, e date not null, constraint p check (s < e))',
            'create table t (s date, e date, period for p (s, e))',
        ],
    ];

    if (MySql::atLeast($connection, '10.8')) {
        $pairs['descending'] = $key('key k (d)', 'key k (d desc)');
    }

    if (MySql::atLeast($connection, '11.7')) {
        $vector = fn (string $options): string => "create table t (v vector(3) not null, vector index k (v) {$options})";
        $pairs['vector options'] = [$vector(''), $vector('M=6 DISTANCE=cosine')];
    }

    return $pairs;
}

foreach (Engines::only('mysql', 'mariadb')->run as $engine) {
    test("{$engine}: the snapshot tells each pair of differing databases apart", function () use ($engine) {
        $same = [];
        $server = null;
        $names = null;

        MySql::onDatabases($engine, function (MySqlConnection $a) use (&$names): void {
            $names = array_keys(mySqlPairs() + mySqlServerPairs($a));
        });

        foreach ($names ?? [] as $name) {
            MySql::onDatabases($engine, function (MySqlConnection $a, MySqlConnection $b) use ($name, &$same): void {
                [$first, $second] = (mySqlPairs() + mySqlServerPairs($a))[$name];

                foreach ([[$a, $first], [$b, $second]] as [$connection, $statements]) {
                    foreach (explode(';;', $statements) as $statement) {
                        $connection->getPdo()->exec($statement);
                    }
                }

                if (MySqlSnapshot::expected(MySqlSnapshot::of($a), $a->isMaria()) === MySqlSnapshot::of($b)) {
                    $same[] = $name;
                }
            });
        }

        expect($names)->not->toBeEmpty()
            ->and($same)->toBe([]);
    });
}

foreach (Engines::only('mysql', 'mariadb')->skip as $engine => $reason) {
    test("{$engine}: snapshot tests")->skip($reason);
}
