<?php

declare(strict_types=1);

use Illuminate\Database\MySqlConnection;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\MySql;

/*
 * MariaDB in strict mode adds some keys only with "on delete no action", which
 * the dump leaves out everywhere else.
 */

/**
 * @param  string  $column  What the referencing column is, besides an integer.
 * @param  string  $target  The same of the referenced one.
 */
function noActionTables(MySqlConnection $connection, string $column, string $target, string $actions, string $prefix = ''): void
{
    $connection->statement("create table {$prefix}parents (id int primary key, code int {$target}, unique by_code (code))");
    $connection->statement("create table {$prefix}children (id int primary key, code int {$column}, key by_code (code), "
        ."constraint child_parent foreign key (code) references {$prefix}parents (code) {$actions})");
}

foreach (MySql::variants() as $variant) {
    test("{$variant}: a key that MariaDB cannot make without it is dumped with no action and loads", function (bool $strict) use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            if (! $a->isMaria()) {
                noActionTables($a, 'not null', 'not null', 'on delete no action on update cascade');
                [$first, $second] = MySql::roundTrip($a, $b);

                expect($first)->not->toContain('no action')->and($second)->toBe($first);

                return;
            }

            noActionTables($a, 'not null', 'null', 'on delete no action on update cascade');
            [$first, $second] = MySql::roundTrip($a, $b);

            expect($first)->toContain("->onDelete('no action')")
                ->and($second)->toBe($first);
            foreach (['parents', 'children'] as $table) {
                expect(MySql::snapshotOfTable($b, $table))->toBe(MySql::snapshotOfTable($a, $table));
            }
        }, ['strict' => $strict]);
    })->with(['strict' => true, 'loose' => false]);

    test("{$variant}: no action is written for no other key", function (string $column, string $target, string $actions) use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) use ($column, $target, $actions) {
            noActionTables($a, $column, $target, $actions);
            [$first, $second] = MySql::roundTrip($a, $b);

            expect($first)->not->toContain('no action')->and($second)->toBe($first);
        });
    })->with([
        'both not null' => ['not null', 'not null', 'on delete no action on update cascade'],
        'both nullable' => ['null', 'null', 'on delete no action on update cascade'],
        'into a column that is not null' => ['null', 'not null', 'on delete no action on update cascade'],
        'no cascade on update' => ['not null', 'null', 'on delete no action on update no action'],
        'cascade on delete' => ['not null', 'null', 'on delete cascade on update cascade'],
    ]);
}

foreach (Engines::only('mariadb')->run as $engine) {
    test("{$engine}: a key made in a looser session with no clause is dumped so that it loads", function () {
        MySql::onDatabases('mariadb', function (MySqlConnection $a, MySqlConnection $b) {
            $a->statement("set session sql_mode = ''");
            noActionTables($a, 'not null', 'null', 'on update cascade');

            [$first, $second] = MySql::roundTrip($a, $b);

            expect($first)->toContain("->onDelete('no action')")->and($second)->toBe($first);
        });
    });

    test("{$engine}: only the key that needs it gets it, with a table prefix and a composite key", function () {
        MySql::onDatabases('mariadb', function (MySqlConnection $a, MySqlConnection $b) {
            $a->statement('create table pre_parents (id int primary key, x int not null, y int null, unique by_pair (x, y))');
            $a->statement('create table pre_children (id int primary key, x int not null, y int not null, key by_pair (x, y), '
                .'constraint needs foreign key (x, y) references pre_parents (x, y) on delete no action on update cascade, '
                .'constraint plain foreign key (id) references pre_parents (id) on update cascade)');

            [$first] = MySql::roundTrip(MySql::onPrefix($a, 'pre_'), MySql::onPrefix($b, 'pre_'));

            expect(substr_count($first, "->onDelete('no action')"))->toBe(1)
                ->and($first)->toMatch("/'needs'\)[^;]*->onDelete\('no action'\)/");
        });
    });
}

foreach (Engines::only('mysql', 'mariadb')->skip as $engine => $reason) {
    test("{$engine}: no action on delete")->skip($reason);
}
