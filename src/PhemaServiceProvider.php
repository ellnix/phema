<?php

declare(strict_types=1);

namespace Phema;

use Illuminate\Support\ServiceProvider;
use Phema\Console\DumpCommand;
use Phema\Console\LoadCommand;

class PhemaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/phema.php', 'phema');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([DumpCommand::class, LoadCommand::class]);
        }

        $this->publishes([
            __DIR__.'/../config/phema.php' => config_path('phema.php'),
        ], 'phema-config');
    }
}
