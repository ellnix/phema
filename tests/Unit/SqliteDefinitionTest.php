<?php

declare(strict_types=1);

use Phema\Read\SqliteDefinition;

// SQLite takes "1_000" only from 3.46, so this cannot be a fixture.
it('reads numbers however SQLite lets them be written', function (string $number) {
    expect(SqliteDefinition::parse("create table t (a integer default {$number}, b text)")->unknown)->toBe([]);
})->with(['0x1F', '1_000', '1_000.5e1_0', '.5']);

it('reads a literal and a comment of any length', function () {
    $long = str_repeat('a', 200_000);
    $definition = SqliteDefinition::parse("create table t (a text default '{$long}' /* {$long} */ collate nocase)");

    expect($definition->unknown)->toBe([])
        ->and($definition->columns[0]['collation'])->toBe('nocase');
});
