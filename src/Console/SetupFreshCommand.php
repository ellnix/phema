<?php

declare(strict_types=1);

namespace Phema\Console;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Phema\Dump\SchemaFile;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\Read\ExtensionTables;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

final class SetupFreshCommand extends Command
{
    use ConfirmableTrait, SetsUpDatabase;

    protected $signature = 'phema:setup:fresh
                {--database= : The database connection to use}
                {--drop-views : Drop all views too}
                {--drop-types : Drop all types too (PostgreSQL only)}
                {--force : Drop without asking in production}';

    protected $description = 'Drop all tables, load the PHP schema and run the pending migrations';

    public function handle(
        SchemaFile $file,
        SchemaLoad $load,
        Loader $loader,
        DatabaseManager $databases,
        ExtensionTables $extensionTables,
    ): int {
        // Everything that can be known to fail is checked before anything is dropped.
        try {
            $schema = $file->load();
        } catch (RuntimeException $error) {
            return $this->refuse($error->getMessage());
        }

        $name = $load->connectionName($this->option('database'));
        $target = WipeTarget::of($databases, $name);

        // db:wipe would only fail here after it has dropped the tables.
        if ($this->option('drop-types') && $target->connection->getDriverName() !== 'pgsql') {
            return $this->refuse('Only PostgreSQL supports --drop-types. Nothing was dropped.');
        }

        $unsafe = $target->unsafePath($this->laravel->basePath());

        if ($unsafe !== null) {
            return $this->refuse("{$unsafe} Nothing was dropped.");
        }

        $database = $target->database();
        $this->printScope($name, $target, $database);

        if (! $this->confirmToProceed() || ! $this->ensureDatabase($name)) {
            return self::FAILURE;
        }

        // Creating a database replaces the connections.
        $target = WipeTarget::of($databases, $name);

        if ($database === null) {
            $this->printScope($name, $target, $target->database());
        }

        try {
            $loader->check($load->connection($name));
        } catch (LoadFailed $error) {
            return $this->refuse($error->getMessage());
        }

        $mismatch = $target->mismatch(new WipeTarget($load->connection($name), $name));

        if ($mismatch !== null) {
            return $this->refuse("{$mismatch} Nothing was dropped.");
        }

        $claim = $target->claim();

        if ($claim !== null) {
            return $this->refuse("{$claim} Nothing was dropped.");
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

        try {
            $left = WipeTarget::of($databases, $name)->leftovers((bool) $this->option('drop-views'), $extensionTables);
        } catch (QueryException $error) {
            return $this->refuse('Phema could not verify the wipe, so nothing was loaded: '.($error->getPrevious()?->getMessage() ?? $error->getMessage()));
        }

        if ($left !== []) {
            return $this->refuse(
                'db:wipe reported success but left ['.implode(', ', array_slice($left, 0, 5)).'], so nothing was loaded. '
                .'Close whatever else uses the database and try again.'
            );
        }

        // Forced past the guard: what db:wipe keeps, such as "dont_drop" tables, stays.
        return $this->loadAndMigrate($load, $name, $schema, true);
    }

    private function refuse(string $reason): int
    {
        $this->components->error(OutputFormatter::escape($reason));

        return self::FAILURE;
    }

    /**
     * Plain lines: components would shorten paths, and --quiet must not hide this.
     */
    private function printScope(string $name, WipeTarget $target, ?string $database): void
    {
        $endpoint = $target->endpoint();
        $schema = $database === null ? null : $target->schema();
        $prefix = $target->connection->getTablePrefix();

        $lines = [
            "This will drop, on the [{$name}] connection:",
            '  database ['.($database ?? $target->connection->getDatabaseName()).']'
                .($database === null ? ', which could not be asked for its name and may not exist yet' : '')
                .($schema === null ? '' : " (current schema [{$schema}])")
                .($endpoint === '' ? '' : " at [{$endpoint}]"),
            ...array_map(
                static fn (string $kind): string => "  - {$kind}",
                $target->scope((bool) $this->option('drop-views'), (bool) $this->option('drop-types')),
            ),
            'Tables Phema did not create are included'.($prefix === '' ? '.' : ", and those without the [{$prefix}] prefix."),
        ];

        foreach ($lines as $line) {
            $this->output->writeln(OutputFormatter::escape($line), OutputInterface::VERBOSITY_QUIET);
        }
    }
}
