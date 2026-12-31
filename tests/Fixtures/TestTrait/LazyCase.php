<?php

declare(strict_types=1);

namespace Phema\Tests\Fixtures\TestTrait;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Phema\Testing\RefreshDatabaseFromSchema;

final class LazyCase extends PreparedTestCase
{
    // As the README has it.
    use LazilyRefreshDatabase, RefreshDatabaseFromSchema {
        LazilyRefreshDatabase::refreshDatabase insteadof RefreshDatabaseFromSchema;
        RefreshDatabaseFromSchema::migrateDatabases insteadof LazilyRefreshDatabase;
    }

    /** The command is the first to query, so the preparation happens inside it. */
    public function test_the_first_query_prepares_without_taking_the_mocked_console(): void
    {
        Artisan::command('prepared:count', function (): void {
            $this->line('rows: '.DB::table('load_parents')->count());
        });

        self::assertSame(0, $this->preparations());

        $command = $this->artisan('prepared:count');
        assert($command instanceof PendingCommand);
        $command->expectsOutput('rows: 0')->assertExitCode(0)->run();

        self::assertSame(1, $this->preparations());
    }

    private function preparations(): int
    {
        $log = (string) getenv('PHEMA_TRAIT_LOG');
        clearstatcache();

        return is_file($log) ? count((array) file($log)) : 0;
    }
}
