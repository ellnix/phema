<?php

declare(strict_types=1);

namespace Phema\Console;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Database\Connection;
use Phema\Dump\SchemaFile;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class SetupFreshCommand extends Command
{
    use ConfirmableTrait, SetsUpDatabase;

    protected $signature = 'phema:setup:fresh
                {--database= : The database connection to use}
                {--drop-views : Drop all views too}
                {--drop-types : Drop all types too (PostgreSQL only)}
                {--force : Drop without asking in production}';

    protected $description = 'Drop all tables, load the PHP schema and run the pending migrations';

    public function handle(SchemaFile $file, SchemaLoad $load, Loader $loader): int
    {
        // Everything that can be known to fail is checked before anything is dropped.
        try {
            $schema = $file->load();
        } catch (RuntimeException $error) {
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }

        $name = $load->connectionName($this->option('database'));
        $connection = $load->connection($name);

        // db:wipe would only fail here after it has dropped the tables.
        if ($this->option('drop-types') && $connection->getDriverName() !== 'pgsql') {
            $this->components->error('Only PostgreSQL supports --drop-types. Nothing was dropped.');

            return self::FAILURE;
        }

        $this->printScope($name, $connection);

        if (! $this->confirmToProceed() || ! $this->ensureDatabase($name)) {
            return self::FAILURE;
        }

        try {
            $loader->check($load->connection($name));
        } catch (LoadFailed $error) {
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }

        $wiped = $this->call('db:wipe', array_filter([
            '--database' => $name,
            '--drop-views' => $this->option('drop-views'),
            '--drop-types' => $this->option('drop-types'),
            '--force' => true,
        ]));

        if ($wiped !== self::SUCCESS) {
            return self::FAILURE;
        }

        // Forced past the guard: what db:wipe keeps, such as "dont_drop" tables, stays.
        return $this->loadAndMigrate($load, $name, $schema, true);
    }

    /**
     * Says what db:wipe is about to drop, which differs by engine.
     */
    private function printScope(string $name, Connection $connection): void
    {
        $views = (bool) $this->option('drop-views');
        $dropped = match ($connection->getDriverName()) {
            // Laravel empties the file of a SQLite database.
            'sqlite' => $this->isSqliteFile($connection)
                ? ['everything in the database file: tables, views and triggers']
                : ['every table and trigger', ...($views ? ['every view'] : [])],
            'pgsql' => [
                sprintf(
                    'every table in the search_path [%s], and whatever depends on one',
                    implode(', ', $connection->getSchemaBuilder()->getCurrentSchemaListing() ?? []),
                ),
                ...($views ? ['every view there'] : []),
                ...($this->option('drop-types') ? ['every type and domain there'] : []),
            ],
            default => ['every table', ...($views ? ['every view'] : [])],
        };

        $this->components->warn(OutputFormatter::escape(
            "Wiping the database [{$connection->getDatabaseName()}] on the [{$name}] connection, including"
            .' tables Phema did not create and tables without the connection\'s prefix.'
        ));
        $this->components->bulletList(array_map(OutputFormatter::escape(...), $dropped));
    }

    private function isSqliteFile(Connection $connection): bool
    {
        $database = $connection->getDatabaseName();

        return $database !== ':memory:' && ! str_contains($database, 'mode=memory');
    }
}
