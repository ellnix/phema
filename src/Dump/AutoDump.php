<?php

declare(strict_types=1);

namespace Phema\Dump;

use Closure;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\DatabaseRefreshed;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\SchemaLoaded;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Arr;
use Phema\Flags;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Dumps once, when the outermost command ends, if it changed the database that
 * was the default when it started. Commands run inside it only leave notes.
 */
final class AutoDump
{
    /** The outermost command: the start and the end of one carry the same object. */
    private ?InputInterface $command = null;

    private string $connection = '';

    /** @var array<array-key, mixed> */
    private array $target = [];

    /** Whether a migration changed that database. */
    private bool $changed = false;

    /** Whether a migration began on it. It may have left something behind, even if none finished. */
    private bool $started = false;

    /** Migration runs that have not ended. One that failed never does, so when in doubt there is no dump. */
    private int $unfinished = 0;

    /**
     * Every console command comes by here, so what only a migration or a dump
     * needs is resolved when there is one.
     */
    public function __construct(
        private readonly Container $app,
        private readonly Config $config,
    ) {}

    /**
     * For work on a database that is not the one to describe, such as preparing
     * a test database: nothing it does leads to a dump later.
     *
     * @param  Closure(): void  $work
     */
    public function unnoticed(Closure $work): void
    {
        $notes = [$this->changed, $this->started, $this->unfinished];

        try {
            $work();
        } finally {
            [$this->changed, $this->started, $this->unfinished] = $notes;
        }
    }

    public function commandStarting(CommandStarting $event): void
    {
        $this->safely(function () use ($event): void {
            $default = $this->config->get('database.default');

            // An application may have no database.
            if ($this->command !== null || ! is_string($default)) {
                return;
            }

            $this->connection = $this->base($default);
            $this->target = $this->target();
            $this->changed = false;
            $this->started = false;
            $this->unfinished = 0;
            $this->command = $event->input;
        });
    }

    public function migrationsStarted(): void
    {
        $this->unfinished++;
    }

    /** Never leads to a dump, only to a warning if the run or its command fails. */
    public function migrationStarted(): void
    {
        $this->safely(function (): void {
            $this->started = $this->started || $this->isDescribed($this->migratorConnection());
        });
    }

    /** One migration of a run: it stays in the database even if the run fails later. */
    public function migrationEnded(): void
    {
        $this->safely(function (): void {
            $this->changed = $this->changed || $this->isDescribed($this->migratorConnection());
        });
    }

    public function migrationsEnded(MigrationsEnded $event): void
    {
        $this->unfinished--;

        $this->safely(function () use ($event): void {
            $this->changed = $this->changed
                || (! ($event->options['pretend'] ?? false) && $this->isDescribed($this->migratorConnection()));
        });
    }

    /** migrate:fresh may have nothing to migrate, and still have emptied the database. */
    public function databaseRefreshed(DatabaseRefreshed $event): void
    {
        $this->safely(function () use ($event): void {
            $this->changed = $this->changed || $this->isDescribed($event->database);
        });
    }

    /** migrate may load a schema:dump file and find nothing left to run. */
    public function schemaLoaded(SchemaLoaded $event): void
    {
        $this->safely(function () use ($event): void {
            $this->changed = $this->changed || $this->isDescribed($event->connectionName);
        });
    }

    public function commandFinished(CommandFinished $event): void
    {
        if ($this->command !== $event->input) {
            // migrate:refresh may fail between its halves, when no run is under way.
            if ($event->exitCode !== 0 && $this->changed) {
                $this->unfinished++;
            }

            return;
        }

        $this->command = null;
        $succeeded = $event->exitCode === 0 && $this->unfinished === 0;

        if ($this->changed || ($this->started && ! $succeeded)) {
            $output = $event->output;
            $this->dump($succeeded, $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output);
        }
    }

    private function dump(bool $succeeded, OutputInterface $output): void
    {
        // The command has done its work, so nothing here may fail it.
        try {
            // Read again: the command may have changed them.
            $flags = $this->app->make(Flags::class);

            if (! $flags->isOn('phema.auto_dump_on_migration') || ! $flags->isOn('phema.dumps_enabled')) {
                return;
            }

            // The database has changed, or may have, so where it cannot be dumped safely that has to be said.
            if (! $succeeded) {
                // With no migration finished, the failed one may well have left nothing behind.
                $state = $this->changed ? 'was not updated' : 'may be out of date';
                // No advice to dump alone: a file dumped while a migration is half applied does not load.
                $this->warn($output, "The schema file {$state} because a migration or its command failed. Fix that first. Once your migrations have run, run phema:dump.");
            } elseif ($this->target() !== $this->target) {
                $this->warn($output, "The schema file was not updated because the connection [{$this->connection}] points to another database now; run phema:dump.");
            } else {
                $this->write($this->connection, $output);
            }
        } catch (Throwable $error) {
            $this->warn($output, "Phema could not update the schema file; run phema:dump once this is solved.\n{$error->getMessage()}");
        }
    }

    private function write(string $name, OutputInterface $output): void
    {
        $connection = $this->app->make(DatabaseManager::class)->connection($name);
        $file = $this->app->make(SchemaFile::class);
        $before = $file->hash();
        $translation = $this->app->make(Dumper::class)->dump($connection);

        if ($file->hash() !== $before) {
            $output->writeln('<info>Schema dumped to ['.OutputFormatter::escape($file->displayPath()).'].</info>');
            $output->writeln(DumpSummary::lines($translation, $connection->getTablePrefix()));
        }
    }

    /** Shown even with --quiet: the file no longer matches the database. */
    private function warn(OutputInterface $output, string $message): void
    {
        $output->writeln('<comment>'.OutputFormatter::escape($message).'</comment>', OutputInterface::VERBOSITY_QUIET);
    }

    /**
     * Listening must never break a command: what goes wrong is reported to the application.
     *
     * @param  Closure(): void  $listener
     */
    private function safely(Closure $listener): void
    {
        try {
            $listener();
        } catch (Throwable $error) {
            try {
                $this->app->make(ExceptionHandler::class)->report($error);
            } catch (Throwable) {
                // Broken logging must not break the command either.
            }
        }
    }

    private function migratorConnection(): ?string
    {
        return $this->app->make(Migrator::class)->getConnection();
    }

    /** Whether this connection, or the default when null, is the one to dump, still on the same database. */
    private function isDescribed(?string $connection): bool
    {
        $name = $connection ?? $this->config->get('database.default');

        return $this->command !== null && is_string($name)
            && $this->base($name) === $this->connection && $this->target() === $this->target;
    }

    /**
     * The settings that say which database the connection stands for.
     *
     * @return array<array-key, mixed>
     */
    private function target(): array
    {
        $settings = (array) $this->config->get("database.connections.{$this->connection}");

        return [
            ...Arr::only($settings, ['driver', 'url', 'host', 'port', 'unix_socket', 'database', 'schema', 'search_path', 'prefix']),
            'read' => data_get($settings, 'read.host'),
            'write' => data_get($settings, 'write.host'),
        ];
    }

    /** "mysql::direct" is the "mysql" connection. */
    private function base(string $connection): string
    {
        return preg_replace('/::(direct|read|write)$/', '', $connection) ?? $connection;
    }
}
