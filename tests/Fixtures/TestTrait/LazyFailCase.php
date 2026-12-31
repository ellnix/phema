<?php

declare(strict_types=1);

namespace Phema\Tests\Fixtures\TestTrait;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Phema\Testing\RefreshDatabaseFromSchema;
use RuntimeException;

/**
 * Run with a schema file that cannot be loaded.
 */
final class LazyFailCase extends PreparedTestCase
{
    use LazilyRefreshDatabase, RefreshDatabaseFromSchema {
        LazilyRefreshDatabase::refreshDatabase insteadof RefreshDatabaseFromSchema;
        RefreshDatabaseFromSchema::migrateDatabases insteadof LazilyRefreshDatabase;
    }

    public function test_no_query_runs_after_a_preparation_that_a_request_caught(): void
    {
        Route::get('/query', fn (): array => DB::select('select 1'));

        $this->get('/query')->assertStatus(500);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Phema could not prepare the test database');

        DB::select('select 1');
    }
}
