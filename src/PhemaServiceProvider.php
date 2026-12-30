<?php

declare(strict_types=1);

namespace Phema;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\DatabaseRefreshed;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Events\SchemaLoaded;
use Illuminate\Support\ServiceProvider;
use Phema\Console\DumpCommand;
use Phema\Console\LoadCommand;
use Phema\Console\SetupCommand;
use Phema\Console\SetupFreshCommand;
use Phema\Dump\AutoDump;
use UnexpectedValueException;

class PhemaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/phema.php', 'phema');
        $this->app->singleton(AutoDump::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            // Decided once every provider has run, so that the application's own can set the
            // settings, and no command pays anything where auto-dump is off.
            $this->app->booted(function (): void {
                if ($this->autoDumps()) {
                    $this->listenForMigrations();
                }
            });
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                DumpCommand::class,
                LoadCommand::class,
                SetupCommand::class,
                SetupFreshCommand::class,
            ]);
        }

        $this->publishes([
            __DIR__.'/../config/phema.php' => config_path('phema.php'),
        ], 'phema-config');
    }

    private function autoDumps(): bool
    {
        $flags = $this->app->make(Flags::class);

        try {
            return $flags->isOn('phema.auto_dump_on_migration') && $flags->isOn('phema.dumps_enabled');
        } catch (UnexpectedValueException) {
            // Listen, so that the mistake is reported after the next migration.
            return true;
        }
    }

    private function listenForMigrations(): void
    {
        $events = $this->app->make(Dispatcher::class);

        foreach ([
            CommandStarting::class => 'commandStarting',
            MigrationsStarted::class => 'migrationsStarted',
            MigrationStarted::class => 'migrationStarted',
            MigrationEnded::class => 'migrationEnded',
            MigrationsEnded::class => 'migrationsEnded',
            DatabaseRefreshed::class => 'databaseRefreshed',
            SchemaLoaded::class => 'schemaLoaded',
            CommandFinished::class => 'commandFinished',
        ] as $event => $method) {
            $events->listen($event, [AutoDump::class, $method]);
        }
    }
}
