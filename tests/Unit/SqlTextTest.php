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
    'a backslash before a line break, which SQL Server drops' => ["a\\\nb", 'mysql mariadb pgsql sqlite'],
    'a backslash before a lone CR' => ["a\\\rb", 'mysql mariadb pgsql sqlite'],
    'a NUL byte' => ["a\0b", 'mysql mariadb'],
]);

it('knows which bytes make "--" a comment on MySQL and MariaDB', function (string $driver) {
    foreach (range(0, 127) as $byte) {
        $tokens = SqlText::tokens('1 --'.chr($byte)."x\n", $driver);
        $comment = array_filter($tokens, fn (array $token): bool => $token['offset'] === 2 && $token['kind'] === 'comment') !== [];

        expect($comment)->toBe(($byte >= 1 && $byte <= 32) || $byte === 127, sprintf('%02X', $byte));
    }
})->with(['mysql', 'mariadb']);

it('refuses a control character outside a string, and keeps it inside one', function (string $driver) {
    $space = $driver === 'sqlite' ? [9, 10, 12, 13] : [9, 10, 11, 12, 13];

    foreach ([...range(0, 31), 127] as $byte) {
        $char = chr($byte);
        $label = sprintf('%02X', $byte);

        expect(SqlText::refusal("(1{$char}+ 1)", $driver) === null)->toBe(in_array($byte, $space, true), "outside, {$label}");

        // A NUL would cut the statement off on PostgreSQL and SQLite.
        expect(SqlText::refusal("'a{$char}b'", $driver) === null)
            ->toBe($byte !== 0 || $driver === 'mysql' || $driver === 'mariadb', "inside, {$label}");
    }
})->with(['mysql', 'mariadb', 'pgsql', 'sqlite']);

it('pairs square brackets like parentheses on PostgreSQL', function (string $sql, bool $accepted) {
    expect(SqlText::refusal($sql, 'pgsql') === null)->toBe($accepted, $sql);
})->with([
    ["ARRAY['a'::text, 'b'::text]", true],
    ["array_to_string(ARRAY['a', 'b'], ',')", true],
    ['(ARRAY[1, 2])[1]', true],
    ['ARRAY[ARRAY[1, 2], ARRAY[3, 4]]', true],
    ["'{a,b}'::text[]", true],
    ['ARRAY[1)', false],
    ['(1]', false],
    ['(ARRAY[1)]', false],
    ['ARRAY[(1])', false],
    ['ARRAY[1', false],
    ['1]', false],
    ['ARRAY[1]]', false],
    ['1], (2', false],
    ['ARRAY[1; 2]', false],
    ['ARRAY[1], 2', false],
]);

it('keeps brackets out of an expression on MySQL and MariaDB, and takes them for a name on SQLite', function () {
    expect(SqlText::refusal('ARRAY[1]', 'mysql'))->not->toBeNull()
        ->and(SqlText::refusal('ARRAY[1]', 'mariadb'))->not->toBeNull()
        ->and(SqlText::refusal('[a)]', 'sqlite'))->toBeNull()
        ->and(SqlText::isBareDefault("ARRAY['a']", 'pgsql'))->toBeFalse();
});

it('leaves a lone word or quoted name of SQLite bare, which parentheses would read as a column', function (string $sql) {
    expect([SqlText::isBareDefault($sql, 'sqlite'), SqlText::isBareDefault("{$sql} /* note */", 'sqlite')])->toBe([true, true]);
})->with(['abc', '"abc"', '`abc`', '[abc]', "'abc'"]);

it('reads an expression as SQL Server does', function (string $sql, bool $accepted) {
    expect(SqlText::refusal($sql, 'sqlsrv') === null)->toBe($accepted, $sql);
})->with([
    'a call' => ['(lower([a]))', true],
    'marks in a string' => ["('a;b,)--/*{}\$\\')", true],
    'a doubled quote' => ["('it''s')", true],
    'a string with N' => ["(N'日本')", true],
    'a string without N' => ["('日本')", false],
    'a lower-case n' => ["(n'日本')", false],
    'a space after N' => ["(N '日本')", false],
    'a word that ends in N' => ["(aN'日本')", false],
    'brackets with brackets' => ['([a)]]b;,]+1)', true],
    'double quotes' => ['("a)""b;"+1)', true],
    'a non-ASCII name' => ['([é]+"ü")', true],
    'a non-ASCII word' => ['(é)', false],
    'a no-break space' => ["(1\u{A0}+1)", false],
    'a nested comment' => ['(1 /* /* ) */ ; */)', true],
    'a comment that only nests here' => ['(1 /* /* */)', false],
    'a line comment that CR ends' => ["(1 --x\r)", true],
    'a line comment at the end' => ['(1) --x', false],
    'a "#", which is no comment' => ["(1 #)\n)", false],
    'an open name in brackets' => ['([a', false],
    'an open string' => ["(N'a", false],
    'a ";"' => ['(1;)', false],
    'a "," outside parentheses' => ['1), (2', false],
    'an ODBC escape' => ['({fn now()})', false],
    'a backslash' => ["(1\\\n)", false],
    'a backslash before a line break' => ["('a\\\nb')", false],
    'a backslash before a lone CR' => ["(N'a\\\rb')", false],
    'a backslash before a break in a name' => ["([a\\\nb])", true],
    // "$-" is a number, so this is no comment.
    'money' => ["(\$-- )\n)", false],
    'a control character' => ["(1\x01+1)", false],
    'a sign in an exponent' => ['(1e- 1)', true],
    'an exponent without digits' => ["(1e--x\n)", true],
    'more than one group' => ['(1) create table x (a int', false],
    'closing what it did not open' => ['1) create table x (a int', false],
]);
