<?php

declare(strict_types=1);

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\MySql;

/*
 * MariaDB in strict mode adds some keys only with "on delete no action", which
 * the dump leaves out everywhere else. MySQL writes the same.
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

foreach (Engines::only('mysql')->run as $engine) {
    test("{$engine}: a key MySQL takes with any of them is written with no action", function (string $actions) {
        MySql::onDatabases('mysql', function (MySqlConnection $a, MySqlConnection $b) use ($actions) {
            noActionTables($a, 'not null', 'null', $actions);

            [$first, $second] = MySql::roundTrip($a, $b);

            expect($first)->toContain("->onDelete('no action')")->and($second)->toBe($first);
        });
    })->with([
        'no clause' => ['on update cascade'],
        'restrict' => ['on delete restrict on update cascade'],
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

foreach (Engines::only('mariadb')->run as $engine) {
    test("{$engine}: columns that differ only in letters some folding takes for one are told apart", function (string $referenced, string $other) {
        MySql::onDatabases('mariadb', function (MySqlConnection $a, MySqlConnection $b) use ($referenced, $other) {
            // The referenced column is not null, its near namesake is nullable.
            $a->statement("set session sql_mode = ''");

            try {
                $a->statement("create table parents (id int primary key, `{$referenced}` int not null, `{$other}` int null, unique by_code (`{$referenced}`))");
            } catch (QueryException $exception) {
                // Before 11.x MariaDB takes "i" and "İ" for one name, so no such table can be.
                expect($exception->getMessage())->toContain('Duplicate column name');

                return;
            }

            $a->statement('create table children (id int primary key, x int not null, key by_x (x), '
                ."constraint plain foreign key (x) references parents (`{$referenced}`) on update cascade)");

            [$first, $second] = MySql::roundTrip($a, $b);

            expect($first)->not->toContain('no action')->and($second)->toBe($first);
        });
    })->with([
        // One to PHP's mb_strtolower().
        'sharp s' => ['ß', 'ẞ'],
        // One to the server's lower().
        'dotted I' => ['i', 'İ'],
    ]);

    test("{$engine}: a key that needs no action leaves the actions of the other keys alone", function () {
        MySql::onDatabases('mariadb', function (MySqlConnection $a, MySqlConnection $b) {
            // All four go from a column that is not null into one that may be.
            $a->statement("set session sql_mode = ''");
            $a->statement('create table parents (id int primary key, code int null, unique by_code (code))');
            $a->statement('create table children (id int primary key, w int not null, x int not null, y int not null, z int not null, '
                .'key by_w (w), key by_x (x), key by_y (y), key by_z (z), '
                .'constraint needs foreign key (w) references parents (code) on delete no action on update cascade, '
                .'constraint both_cascade foreign key (x) references parents (code) on delete cascade on update cascade, '
                .'constraint delete_cascade foreign key (y) references parents (code) on delete cascade, '
                .'constraint plain foreign key (z) references parents (code))');

            [$first, $second] = MySql::roundTrip($a, $b);

            expect(substr_count($first, "->onDelete('no action')"))->toBe(1)
                ->and($first)->toMatch("/'needs'\)[^;]*->onDelete\('no action'\)/")
                ->toMatch("/'both_cascade'\)[^;]*->onDelete\('cascade'\)/")
                ->toMatch("/'delete_cascade'\)[^;]*->onDelete\('cascade'\)/")
                ->and($second)->toBe($first)
                ->and(MySql::snapshotOfTable($b, 'children'))->toBe(MySql::snapshotOfTable($a, 'children'));
        });
    });
}

foreach (Engines::only('mysql', 'mariadb')->skip as $engine => $reason) {
    test("{$engine}: no action on delete")->skip($reason);
}
