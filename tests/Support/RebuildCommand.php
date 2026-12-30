<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Console\Command;

/**
 * A command of an application that refreshes through $this->call(), which
 * raises no command events.
 */
final class RebuildCommand extends Command
{
    protected $signature = 'app:rebuild {--database=} {--path=} {--realpath}';

    public function handle(): void
    {
        $this->call('migrate:refresh', [
            '--database' => $this->option('database'),
            '--path' => $this->option('path'),
            '--realpath' => true,
        ]);
    }
}
