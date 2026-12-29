<?php

declare(strict_types=1);

namespace Phema;

use Illuminate\Support\ServiceProvider;

class PhemaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/phema.php', 'phema');
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/phema.php' => config_path('phema.php'),
        ], 'phema-config');
    }
}
