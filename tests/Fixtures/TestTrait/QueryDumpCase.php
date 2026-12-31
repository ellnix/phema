<?php

declare(strict_types=1);

namespace Phema\Tests\Fixtures\TestTrait;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\DB;
use Phema\Testing\RefreshDatabaseFromSchema;

/**
 * The preparation starts with a query of the test, so phema:setup:fresh is the
 * outermost command, which is when auto-dump would write.
 */
final class QueryDumpCase extends PreparedTestCase
{
    use LazilyRefreshDatabase, RefreshDatabaseFromSchema, WithConsoleEvents {
        LazilyRefreshDatabase::refreshDatabase insteadof RefreshDatabaseFromSchema;
        RefreshDatabaseFromSchema::migrateDatabases insteadof LazilyRefreshDatabase;
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('phema.auto_dump_on_migration', true);
    }

    public function test_the_preparation_itself_does_not_dump(): void
    {
        self::assertSame(0, DB::table('load_parents')->count());
        self::assertTrue(config('phema.dumps_enabled'));
    }
}
