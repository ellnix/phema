<?php

declare(strict_types=1);

use Illuminate\Database\MySqlConnection;
use Phema\Model\Problem;
use Phema\Model\Table;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\Make;
use Phema\Tests\Support\MySql;
use Phema\Tests\Support\Printed;
use Phema\Translate\MySqlTypes;

/**
 * Raw DDL with one column for every entry of the type map.
 */
function mySqlTypeTable(MySqlConnection $connection): string
{
    $maria = $connection->isMaria();
    $types = [
        'tinyint(1)', 'tinyint(1) unsigned', 'tinyint', 'tinyint unsigned',
        'smallint', 'smallint unsigned', 'mediumint', 'mediumint unsigned',
        'int', 'int unsigned', 'bigint', 'bigint unsigned',
        'char(36)', 'char(26)', 'varchar(255)', 'varchar(17)',
        'tinytext', 'text', 'mediumtext', 'longtext', 'blob', 'binary(16)', 'varbinary(16)',
        'decimal(12,6)', 'decimal(12,6) unsigned', 'float', 'float unsigned', 'double', 'double unsigned',
        'date', 'datetime', 'datetime(6)', 'time', 'time(3)', 'timestamp null', 'timestamp(6) null', 'year', 'json',
        'geometry', 'point', 'linestring', 'polygon', 'geometrycollection',
        'multipoint', 'multilinestring', 'multipolygon',
        $maria ? 'point ref_system_id=4326' : 'point srid 4326',
        "enum('a','b,b','quote''x','😀b')", "set('a','bb','quote''x')",
    ];

    // The mysql driver cannot create MariaDB's own UUID type.
    if ($maria && $connection->getDriverName() === 'mariadb' && MySql::atLeast($connection, '10.7')) {
        $types[] = 'uuid';
    }

    if ($maria && MySql::atLeast($connection, '11.7')) {
        $types[] = 'vector(3)';
    }

    // The catalog cannot show characters outside utf8mb3 in an enum.
    $types = array_map(fn (string $type): string => str_replace(",'😀b'", '', $type), $types);
    $columns = array_map(fn (string $type, int $i): string => "c{$i} {$type}", $types, array_keys($types));

    return 'create table types ('.implode(', ', $columns).')';
}

foreach (MySql::variants() as $variant) {
    test("{$variant}: refuses the facts that have no exact call", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $types = new MySqlTypes($a);
            $key = fn (string ...$columns): Table => Make::table(indexes: [Make::index('primary', array_values($columns), 'primary')]);
            $refused = [
                'a backslash in an enum' => [Make::column(type: "enum('a\\\\b')", enum: ['a\\b']), Make::table()],
                'a binary default' => [Make::column(type: 'binary(4)', default: 'a'), Make::table()],
                'SRID 0' => [Make::column(type: 'point', srid: 0), Make::table()],
                'ON UPDATE elsewhere' => [Make::column(type: 'int', onUpdate: 'current_timestamp'), Make::table()],
                'counting outside the key' => [Make::column(type: 'int', autoIncrement: true), $key('id')],
                'counting second in the key' => [Make::column(type: 'int', autoIncrement: true), $key('id', 'title')],
                'a counting float' => [Make::column(type: 'float', autoIncrement: true), $key('title')],
                'an empty varchar' => [Make::column(type: 'varchar(0)'), Make::table()],
            ];

            foreach ($refused as $case => [$column, $table]) {
                expect($types->column($column, $table))->toBeInstanceOf(Problem::class, $case);
            }
        });
    });

    test("{$variant}: every entry of the type map creates the type it was read from", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $a->statement(mySqlTypeTable($a));

            $translation = MySql::translate($a);
            expect(Printed::problems($translation))->toBe([]);

            MySql::roundTrip($a, $b);
            MySql::assertLoadedAs($a, $b);
        });
    });

    test("{$variant}: refuses the types that have no exact method", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $types = ['bit', 'tinyblob', 'mediumblob', 'longblob', 'float(8,2)', 'double(8,2)', 'int zerofill'];

            if ($a->isMaria()) {
                $types[] = 'varchar(100) compressed';
            }

            if ($a->isMaria() && MySql::atLeast($a, '10.10')) {
                array_push($types, 'inet4', 'inet6');
            }

            if ($a->getDriverName() === 'mysql' && $a->isMaria() && MySql::atLeast($a, '10.7')) {
                $types[] = 'uuid';
            }

            $columns = array_map(fn (string $type, int $i): string => "c{$i} {$type}", $types, array_keys($types));
            $a->statement('create table types ('.implode(', ', $columns).')');

            $expected = array_map(fn (int $i): string => "column:types.c{$i}", array_keys($types));
            sort($expected);

            expect(Printed::problems(MySql::translate($a)))->toBe($expected);
        });
    });
}

foreach (Engines::only('mysql', 'mariadb')->skip as $engine => $reason) {
    test("{$engine}: type map tests")->skip($reason);
}
