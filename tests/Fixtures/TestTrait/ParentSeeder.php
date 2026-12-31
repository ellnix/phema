<?php

declare(strict_types=1);

namespace Phema\Tests\Fixtures\TestTrait;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class ParentSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('load_parents')->insert(['id' => 7]);
    }
}
