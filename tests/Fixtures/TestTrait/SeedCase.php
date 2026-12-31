<?php

declare(strict_types=1);

namespace Phema\Tests\Fixtures\TestTrait;

use Illuminate\Support\Facades\DB;
use Phema\Testing\RefreshDatabaseFromSchema;

final class SeedCase extends PreparedTestCase
{
    use RefreshDatabaseFromSchema;

    protected string $seeder = ParentSeeder::class;

    public function test_one_test_sees_the_seed(): void
    {
        self::assertSame(1, DB::table('load_parents')->count());
    }

    public function test_the_next_sees_it_too(): void
    {
        self::assertSame(1, DB::table('load_parents')->count());
    }
}
