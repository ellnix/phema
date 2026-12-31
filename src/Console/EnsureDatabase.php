<?php

declare(strict_types=1);

namespace Phema\Console;

use Closure;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use Illuminate\Database\QueryException;
use Phema\LaravelCleanup;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Offers to create a missing database exactly as migrate does, by running only
 * migrate's own check. Not registered: the setup commands call it by class.
 *
 * @internal
 */
final class EnsureDatabase extends MigrateCommand
{
    protected $signature = 'phema:ensure-database
                {--database= : The database connection to use}
                {--force : Create a missing database without asking}';

    protected $description = 'Create the database if it is missing';

    public function handle(): int
    {
        $name = $this->option('database');

        try {
            LaravelCleanup::around(
                fn (Closure $callback): mixed => $this->migrator->usingConnection(is_string($name) ? $name : null, $callback),
                fn () => $this->repositoryExists(),
            );
        } catch (QueryException $error) {
            $this->components->error($error->getPrevious()?->getMessage() ?? $error->getMessage(), OutputInterface::VERBOSITY_QUIET);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
