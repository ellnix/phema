<?php

declare(strict_types=1);

namespace Phema\Tests\Fixtures\TestTrait;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Schema;
use Phema\Testing\RefreshDatabaseFromSchema;

/**
 * With console events and auto-dump on, as an application has them.
 */
final class DumpCase extends PreparedTestCase
{
    use RefreshDatabaseFromSchema, WithConsoleEvents;

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('phema.auto_dump_on_migration', true);
    }

    public function test_the_pending_migration_ran_and_dumps_are_on_again(): void
    {
        self::assertTrue(Schema::hasTable('later'));
        self::assertTrue(config('phema.auto_dump_on_migration'));
        self::assertTrue(config('phema.dumps_enabled'));
    }
}
