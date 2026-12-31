<?php

declare(strict_types=1);

namespace Phema\Tests\Fixtures\TestTrait;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Phema\Testing\RefreshDatabaseFromSchema;

/**
 * The preparation happens inside a command that auto-dump is watching.
 */
final class LazyDumpCase extends PreparedTestCase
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

    public function test_the_command_that_queried_first_does_not_dump(): void
    {
        Artisan::command('prepared:count', function (): void {
            $this->line('rows: '.DB::table('load_parents')->count());
        });

        $command = $this->artisan('prepared:count');
        assert($command instanceof PendingCommand);
        $command->expectsOutput('rows: 0')->assertExitCode(0)->run();
    }
}
