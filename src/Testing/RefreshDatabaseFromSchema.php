<?php

declare(strict_types=1);

namespace Phema\Testing;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Throwable;

/**
 * Laravel's RefreshDatabase, preparing the database with phema:setup:fresh
 * instead of migrate:fresh. The once per run, the transaction around each test
 * and the hooks stay Laravel's.
 */
trait RefreshDatabaseFromSchema
{
    use RefreshDatabase;

    /**
     * Without a return type, as Laravel's has none, so that an override needs none.
     *
     * @return void
     */
    protected function migrateDatabases()
    {
        try {
            app(PrepareTestDatabase::class)->from($this->migrateFreshUsing());
        } catch (Throwable $error) {
            // LazilyRefreshDatabase has noted that it ran. A failure that a request
            // of the test catches would leave the next query on an unprepared database.
            RefreshDatabaseState::$lazilyRefreshed = false;

            throw $error;
        }
    }
}
