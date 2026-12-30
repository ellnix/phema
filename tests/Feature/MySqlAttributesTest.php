<?php

declare(strict_types=1);

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Phema\Model\Column;
use Phema\Read\MySqlInspector;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\MySql;
use Phema\Tests\Support\Printed;

/**
 * @return array<string, Column> By name.
 */
function mySqlColumns(MySqlConnection $connection, string $table): array
{
    $columns = [];

    foreach (MySql::read($connection)->tables as $read) {
        foreach ($read->name === $table ? $read->columns : [] as $column) {
            $columns[$column->name] = $column;
        }
    }

    return $columns;
}

foreach (MySql::variants() as $variant) {
    test("{$variant}: tells literal defaults from expressions and creates both again", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $maria = $a->isMaria();
            $uuid = $maria ? 'uuid()' : '(uuid())';
            $a->statement(<<<SQL
                create table defaults (
                    literal_uuid varchar(50) default 'uuid()',
                    expression_uuid varchar(50) default {$uuid},
                    literal_null varchar(10) default 'NULL',
                    no_default varchar(10),
                    empty_string varchar(10) default '',
                    quoted varchar(20) default 'it''s "é"',
                    emoji varchar(10) default '😀?',
                    question varchar(10) default 'why?',
                    enum_emoji enum('a','b') default 'b',
                    enabled boolean default true,
                    disabled boolean default false,
                    small tinyint(1) default 42,
                    negative int default -5,
                    huge bigint unsigned default 18446744073709551615,
                    price decimal(8,2) default 1.5,
                    ratio double default 1e20,
                    made year default 2024,
                    at_time time default '10:00:00',
                    created datetime default current_timestamp,
                    updated datetime(2) default current_timestamp(2) on update current_timestamp(2),
                    stamped timestamp(3) null default current_timestamp(3) on update current_timestamp(3),
                    touched timestamp null default null on update current_timestamp,
                    sum_of int default (1 + 1),
                    later datetime default ('2020-01-01' + interval 1 day),
                    today date default (curdate()),
                    text_expression varchar(30) default (concat('é\\'\\\\', 'b')),
                    emoji_expression varchar(30) default (concat('é', 'x'))
                )
                SQL);

            $columns = mySqlColumns($a, 'defaults');

            expect([$columns['literal_uuid']->default, $columns['literal_uuid']->defaultIsExpression])->toBe(['uuid()', false])
                ->and([$columns['expression_uuid']->default, $columns['expression_uuid']->defaultIsExpression])->toBe(['uuid()', true])
                ->and([$columns['literal_null']->default, $columns['literal_null']->defaultIsExpression])->toBe(['NULL', false])
                ->and($columns['no_default']->default)->toBeNull()
                ->and($columns['empty_string']->default)->toBe('')
                ->and($columns['quoted']->default)->toBe('it\'s "é"')
                ->and($columns['emoji']->default)->toBe('😀?')
                ->and($columns['question']->default)->toBe('why?')
                ->and($columns['enabled']->default)->toBe('1')
                ->and($columns['huge']->default)->toBe('18446744073709551615')
                ->and($columns['created']->defaultIsExpression)->toBeTrue()
                ->and(strtolower((string) $columns['updated']->onUpdate))->toBe('current_timestamp(2)')
                ->and($columns['text_expression']->default)->toContain('é');

            $translation = MySql::translate($a);
            expect(Printed::problems($translation))->toBe([])
                ->and(Printed::tables($translation)['defaults'])
                ->toContain("boolean('enabled').default(true).nullable()", "boolean('disabled').default(false).nullable()");

            MySql::roundTrip($a, $b);
            MySql::assertLoadedAs($a, $b);
        });
    });

    test("{$variant}: reads every ASCII byte of a default as it is", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $bytes = implode('', array_map(chr(...), range(0, 127)));
            // Laravel writes no backslash in an enum value, and "?" may stand for anything there.
            $value = str_replace(['\\', '?'], '', $bytes);
            $a->getPdo()->exec('create table bytes (d varchar(200) default '.$a->getPdo()->quote($bytes)
                .', e enum('.$a->getPdo()->quote($value).') default '.$a->getPdo()->quote($value).')');

            $columns = mySqlColumns($a, 'bytes');

            expect($columns['d']->default)->toBe($bytes)
                ->and($columns['e']->enum)->toBe([$value])
                ->and($columns['e']->default)->toBe($value);

            MySql::roundTrip($a, $b);
            MySql::assertLoadedAs($a, $b);
        });
    });

    test("{$variant}: reads every ASCII byte of a text default, which MariaDB escapes differently", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            // MySQL takes no literal default for text.
            if (! $a->isMaria()) {
                expect(fn () => $a->statement("create table bytes (d text default 'x')"))->toThrow(QueryException::class);

                return;
            }

            // With a "?" the inspector would ask for the value instead of reading the literal.
            $bytes = str_replace('?', '', implode('', array_map(chr(...), range(0, 127))));
            $a->getPdo()->exec('create table bytes (d text default '.$a->getPdo()->quote($bytes)
                .', j json default '.$a->getPdo()->quote($bytes).')');

            $columns = mySqlColumns($a, 'bytes');

            expect([$columns['d']->default, $columns['j']->default])->toBe([$bytes, $bytes]);

            MySql::roundTrip($a, $b);
            MySql::assertLoadedAs($a, $b);
        });
    });

    test("{$variant}: reads and creates combined column attributes", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $maria = $a->isMaria();
            $point = $maria ? 'point ref_system_id=4326' : 'point srid 4326';
            $notNull = $maria ? '' : ' not null';
            $a->statement(<<<SQL
                create table facts (
                    title varchar(100) collate utf8mb4_bin default 'plain' comment 'it''s "a" é comment',
                    latin varchar(20) collate latin1_bin,
                    payload json,
                    doubled int,
                    virtual_one varchar(200) generated always as (concat(title, 'x\\'é')) virtual invisible,
                    stored_one varchar(200) generated always as (concat(title, '?')) stored{$notNull},
                    hidden int invisible default 1,
                    changed datetime invisible default current_timestamp on update current_timestamp,
                    location {$point},
                    choices enum('a','b,b','quote''x') default 'quote''x' comment 'pick'
                )
                SQL);
            $a->statement('create table hidden_auto (id int auto_increment invisible primary key, name int)');

            $columns = mySqlColumns($a, 'facts');

            expect($columns['title']->collation)->toBe('utf8mb4_bin')
                ->and($columns['doubled']->collation)->toBeNull()
                ->and($columns['payload']->type)->toBe('json')
                ->and($columns['payload']->collation)->toBeNull()
                ->and($columns['virtual_one']->generated)->toContain('concat')
                ->and($columns['virtual_one']->stored)->toBeFalse()
                ->and($columns['virtual_one']->invisible)->toBeTrue()
                ->and($columns['stored_one']->stored)->toBeTrue()
                ->and($columns['location']->srid)->toBe(4326)
                ->and($columns['choices']->enum)->toBe(['a', 'b,b', "quote'x"])
                ->and(mySqlColumns($a, 'hidden_auto')['id']->autoIncrement)->toBeTrue()
                ->and(mySqlColumns($a, 'hidden_auto')['id']->invisible)->toBeTrue();

            $translation = MySql::translate($a);
            expect(Printed::problems($translation))->toBe([]);

            MySql::roundTrip($a, $b);
            MySql::assertLoadedAs($a, $b);
        });
    });

    test("{$variant}: creates counting keys, indexes and foreign keys again", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            foreach (['tinyint', 'smallint', 'mediumint', 'int', 'bigint'] as $type) {
                $a->statement("create table signed_{$type} (id {$type} auto_increment primary key)");
                $a->statement("create table unsigned_{$type} (id {$type} unsigned auto_increment primary key)");
            }

            $a->statement('create table flag (id tinyint(1) auto_increment primary key)');
            $a->statement('create table composite (id int unsigned auto_increment, other int, primary key (id, other))');
            $a->statement('create table parents (id bigint unsigned primary key, part int not null, unique key parts (id, part))');
            $a->statement(<<<'SQL'
                create table children (
                    id int primary key,
                    a bigint unsigned, b bigint unsigned, c bigint unsigned, d bigint unsigned, e int,
                    title varchar(100), body text, spot point not null,
                    unique key title_unique (title),
                    key pair (d, e),
                    fulltext key body_fulltext (body),
                    spatial key spot_spatial (spot),
                    constraint fk_none foreign key (a) references parents (id),
                    constraint fk_restrict foreign key (b) references parents (id) on delete restrict on update restrict,
                    constraint fk_cascade foreign key (c) references parents (id) on delete cascade on update cascade,
                    constraint fk_pair foreign key (d, e) references parents (id, part) on delete set null on update set null
                )
                SQL);

            $keys = [];

            foreach ((new MySqlInspector)->foreignKeyFacts($a)['children'] as $name => $fact) {
                $keys[$name] = [$fact['onDelete'] ?? null, $fact['onUpdate'] ?? null];
            }

            // MariaDB does not tell "restrict" from no action.
            $restrict = $a->isMaria() ? null : 'restrict';
            expect($keys)->toEqual([
                'fk_none' => [null, null],
                'fk_restrict' => [$restrict, $restrict],
                'fk_cascade' => ['cascade', 'cascade'],
                'fk_pair' => ['set null', 'set null'],
            ]);

            $translation = MySql::translate($a);
            expect(Printed::problems($translation))->toBe([]);

            MySql::roundTrip($a, $b);
            MySql::assertLoadedAs($a, $b);
        });
    });
}

foreach (Engines::only('mysql', 'mariadb')->skip as $engine => $reason) {
    test("{$engine}: attribute tests")->skip($reason);
}
