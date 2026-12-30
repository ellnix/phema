<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

/**
 * A seeder that runs a command of its own, as cache resets in seeders do.
 */
final class CommandRunningSeeder extends Seeder
{
    public function run(): void
    {
        Artisan::call('migrate:status');
        $path = config('phema.test_seeder_path');

        if (is_string($path)) {
            Artisan::call('migrate', ['--path' => $path, '--realpath' => true]);
            $file = config('phema.schema_file');
            config(['phema.test_dumped_during_seeding' => is_string($file) && is_file($file)]);
        }
    }
}
