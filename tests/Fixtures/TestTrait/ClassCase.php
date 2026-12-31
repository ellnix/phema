<?php

declare(strict_types=1);

namespace Phema\Tests\Fixtures\TestTrait;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Testing\RefreshDatabaseFromSchema;

final class ClassCase extends PreparedTestCase
{
    use RefreshDatabaseFromSchema;

    /** @var list<string> */
    private array $hooks = [];

    protected function beforeRefreshingDatabase(): void
    {
        $this->hooks[] = 'before';
    }

    protected function afterRefreshingDatabase(): void
    {
        $this->hooks[] = 'after';
    }

    public function test_one_test_writes(): void
    {
        $this->check();
    }

    public function test_the_next_does_not_see_it(): void
    {
        $this->check();
    }

    private function check(): void
    {
        self::assertSame(['before', 'after'], $this->hooks);
        self::assertTrue(Schema::hasTable('later'));
        self::assertSame(1, DB::transactionLevel());
        self::assertSame(0, DB::table('load_parents')->count());

        DB::table('load_parents')->insert(['id' => 1]);
    }
}
