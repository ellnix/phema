<?php

declare(strict_types=1);

namespace Phema\Console;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\WipeCommand;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Phema\Dump\SchemaFile;
use Phema\Dump\SchemaShape;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\PhemaSchema;
use Phema\Read\ExtensionTables;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class SetupFreshCommand extends Command
{
    use ConfirmableTrait, SetsUpDatabase;

    protected $signature = 'phema:setup:fresh
                {--database= : The database connection to use}
                {--drop-views : Drop all views too}
                {--drop-types : Drop all types too (PostgreSQL only)}
                {--force : Drop without asking in production}';

    protected $description = 'Drop all tables, load the PHP schema and run the pending migrations';

    /** Whether db:wipe has been seen to empty the database. */
    private bool $dropped = false;

    public function handle(
        SchemaFile $file,
        SchemaLoad $load,
        Loader $loader,
        DatabaseManager $databases,
        ExtensionTables $extensionTables,
    ): int {
        // Everything that can be known to fail is checked before anything is dropped.
        if ($this->isProhibited()) {
            $this->components->warn('This command is prohibited from running in this environment.', OutputInterface::VERBOSITY_QUIET);

            return self::FAILURE;
        }

        try {
            $schema = $file->load();
        } catch (RuntimeException $error) {
            return $this->refuse($error->getMessage());
        }

        // Only the load would call it, when the tables are gone. It may hold anything.
        $migrations = $schema->migrations();

        if (array_filter($migrations, is_string(...)) !== $migrations) {
            return $this->refuse('The migrations() of the schema file must return a list of names. Nothing was dropped.');
        }

        $name = $load->connectionName($this->option('database'));
        $refusal = $load->refusal($name);

        if ($refusal !== null) {
            return $this->refuse("{$refusal} Nothing was dropped.");
        }

        $target = WipeTarget::of($databases, $name);

        // db:wipe would only fail here after it has dropped the tables.
        if ($this->option('drop-types') && $target->connection->getDriverName() !== 'pgsql') {
            return $this->refuse('Only PostgreSQL supports --drop-types. Nothing was dropped.');
        }

        $unsafe = $target->unsafePath($this->laravel->basePath());

        if ($unsafe !== null) {
            return $this->refuse("{$unsafe} Nothing was dropped.");
        }

        // Any other file is not run before the wipe: it may not bear running twice.
        $checkable = SchemaShape::matches($file->source());

        if (! $checkable) {
            $this->components->warn(
                'The schema file was changed by hand beyond what Phema can check before the wipe. '
                .'If the load fails, the old tables are gone.',
                OutputInterface::VERBOSITY_QUIET,
            );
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
            return $this->refuse("{$error->reason} Nothing was dropped.");
        }

        $mismatch = $target->mismatch(new WipeTarget($load->connection($name), $name));

        if ($mismatch !== null) {
            return $this->refuse("{$mismatch} Nothing was dropped.");
        }

        if ($checkable) {
            try {
                $loader->dryRun($load->connection($name), $schema);
            } catch (LoadFailed $error) {
                return $this->refuse("{$error->reason} Nothing was dropped.");
            }
        }

        $wal = $target->usesWal();
        $claim = $target->claim();

        if ($claim !== null) {
            return $this->refuse("{$claim} Nothing was dropped.");
        }

        $this->dropped = false;

        // Rendered here rather than by the kernel, so that what was lost comes last.
        try {
            $status = $this->wipeAndLoad($load, $databases, $extensionTables, $name, $schema);
        } catch (Throwable $error) {
            $handler = $this->laravel->make(ExceptionHandler::class);
            $handler->report($error);
            $handler->renderForConsole($this->output, $error);
            $status = self::FAILURE;
        }

        // claim() turned it off.
        if ($wal && ! $target->restoreWal()) {
            $this->components->warn('The SQLite database is no longer in WAL mode.', OutputInterface::VERBOSITY_QUIET);
        }

        if ($status !== self::SUCCESS) {
            $this->reportWhatIsLeft($databases, $extensionTables, $name);
        }

        return $status;
    }

    private function wipeAndLoad(
        SchemaLoad $load,
        DatabaseManager $databases,
        ExtensionTables $extensionTables,
        string $name,
        PhemaSchema $schema,
    ): int {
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
        $this->dropped = true;

        return $this->loadAndMigrate($load, $name, $schema, true, afterWipe: true);
    }

    /**
     * A failure from here on has already cost the old tables, which no other message says.
     */
    private function reportWhatIsLeft(DatabaseManager $databases, ExtensionTables $extensionTables, string $name): void
    {
        try {
            $tables = WipeTarget::of($databases, $name)->leftovers(false, $extensionTables);
            $count = count($tables);
            $left = $count === 0
                ? 'It has no tables now.'
                : "It has {$count} ".($count === 1 ? 'table' : 'tables').' now ['.implode(', ', array_slice($tables, 0, 5)).($count > 5 ? ', ...' : '').'].';
        } catch (Throwable) {
            $left = 'What it holds now could not be read.';
        }

        $lost = $this->dropped ? 'the old tables were dropped' : 'the old tables may have been dropped';

        $this->components->error(OutputFormatter::escape(
            "phema:setup:fresh failed on the [{$name}] connection after the wipe began: {$lost}. {$left} "
            .'Restore from a backup if you need that data. Running the command again will not help until the cause above is fixed.'
        ), OutputInterface::VERBOSITY_QUIET);
    }

    /**
     * What DB::prohibitDestructiveCommands() sets. db:wipe would say it too, but
     * only after questions were asked and a missing database created.
     */
    private function isProhibited(): bool
    {
        foreach ([WipeCommand::class, FreshCommand::class] as $command) {
            if ((new ReflectionProperty($command, 'prohibitedFromRunning'))->getValue() === true) {
                return true;
            }
        }

        return false;
    }

    private function refuse(string $reason): int
    {
        $this->components->error(OutputFormatter::escape($reason), OutputInterface::VERBOSITY_QUIET);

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
