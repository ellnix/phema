<?php

declare(strict_types=1);

use Phema\SqlText;

it('confines an expression to its place', function (string $sql, string $drivers) {
    foreach (['mysql', 'mariadb', 'pgsql', 'sqlite'] as $driver) {
        expect(SqlText::refusal($sql, $driver) === null)->toBe(str_contains($drivers, $driver), "{$driver}: {$sql}");
    }
})->with([
    'plain' => ['1 + 1', 'mysql mariadb pgsql sqlite'],
    'marks in a string' => ["concat('a;b', ',)', '--', '/*!', 'it''s')", 'mysql mariadb pgsql sqlite'],
    'a closed comment' => ['(1 /* note */)', 'mysql mariadb pgsql sqlite'],
    'a line comment that ends' => ["(1 -- note\n)", 'mysql mariadb pgsql sqlite'],
    'subtracting a negative' => ["(5--1\n)", 'mysql mariadb pgsql sqlite'],
    'an open string' => ["'a", ''],
    'an open quoted name' => ['"a', ''],
    'an open comment' => ['1 /* a', ''],
    'a line comment at the end' => ['1 -- a', ''],
    'one parenthesis too many' => ['1)', ''],
    'one parenthesis too few' => ['(1', ''],
    'closing and opening again' => ['1) , (2', ''],
    'a ";"' => ['1;', ''],
    'a ";" in parentheses' => ['(1;)', ''],
    'a "," outside parentheses' => ['1, b int', ''],
    'a backslash before a quote' => ["('\\'')", 'mysql mariadb'],
    'a backslash that ends a string elsewhere' => ["('\\' || ')) -- ')", 'pgsql sqlite'],
    'a comment the server runs' => ['(1 /*!), x int default (2 */)', 'pgsql sqlite'],
    'a comment MariaDB runs' => ['(1 /*M! + 1 */)', 'pgsql sqlite'],
    'a double quoted string' => ["concat(\"a'b\")", 'mysql mariadb pgsql sqlite'],
    'a name ending in a backslash' => ['("a\\")', 'pgsql sqlite'],
    'a backtick' => ['(`a)`)', 'mysql mariadb sqlite'],
    'brackets' => ['([a)])', 'sqlite'],
    'a "#" comment' => ["(1 # )\n)", 'mysql mariadb'],
    'dollar quoting' => ['($q$ ) ; $q$)', 'pgsql'],
    'an escape string' => ["(E'\\'')", 'mysql mariadb pgsql'],
    'an escape string continued' => ["(E'a'\n'\\'')", 'mysql mariadb'],
    'a nested comment' => ['(1 /* /* */ ) */)', 'pgsql'],
    'bytes that are not UTF-8' => ["'\xbf\x27'", ''],
    'a NUL byte' => ["'a\0'", 'mysql mariadb'],
    'brackets around a parenthesis' => ['(1 [(] )', 'sqlite'],
    'a JSON path in a string' => ["json_extract(a, '$[0]')", 'mysql mariadb pgsql sqlite'],
    'a variable that takes parentheses' => ['(@a(x) )', 'mysql mariadb pgsql'],
    'an array' => ['(ARRAY[1,2])', 'pgsql sqlite'],
]);

it('leaves bare only what cannot say more than a value', function (string $sql, bool $bare) {
    expect(SqlText::isBareDefault($sql, 'pgsql'))->toBe($bare);
})->with([
    ['(a + b)', true], ['((a) || (b))', true], ['(a) check (b)', false], ['(1) /* note */', true],
    ["'a'", true], ["'a' collate c", false], ['-1.5', true], ['NULL', true], ['current_timestamp', true],
    ["x'ff'", true], ["b '1'", false], ["lower('a')", false], ['now()', false], ['1 unique', false],
]);

it('keeps the current time of MySQL bare, which parentheses would change', function (string $sql) {
    expect([SqlText::isBareDefault($sql, 'mysql'), SqlText::isBareDefault($sql, 'mariadb')])->toBe([true, true]);
})->with(['CURRENT_TIMESTAMP', 'current_timestamp(3)', 'now()', 'NOW(6)']);

it('knows which values stay between their quotes', function (string $value, string $drivers) {
    foreach (['mysql', 'mariadb', 'pgsql', 'sqlite', 'sqlsrv'] as $driver) {
        expect(SqlText::quotes($value, $driver))->toBe(in_array($driver, explode(' ', $drivers), true), "{$driver}: {$value}");
    }
})->with([
    'a doubled quote' => ["a''b;c?", 'mysql mariadb pgsql sqlite sqlsrv'],
    'a single quote' => ["a'b", ''],
    'a backslash at the end' => ['a\\', 'pgsql sqlite sqlsrv'],
    'a NUL byte' => ["a\0b", 'mysql mariadb'],
]);
