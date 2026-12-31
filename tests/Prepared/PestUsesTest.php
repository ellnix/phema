<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Phema\Testing\RefreshDatabaseFromSchema;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\FixtureSchemaTestCase;

if (Engines::only('sqlite')->run === []) {
    return;
}

pest()->extend(FixtureSchemaTestCase::class)->use(RefreshDatabaseFromSchema::class);

it('gets the schema through pest()->use(), in a transaction', function (int $ignored) {
    expect(DB::transactionLevel())->toBe(1)
        ->and(DB::table('load_parents')->count())->toBe(0);

    DB::table('load_parents')->insert(['id' => 1]);
})->with([1, 2]);
