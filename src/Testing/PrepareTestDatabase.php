<?php

declare(strict_types=1);

namespace Phema\Testing;

use Closure;
use Illuminate\Console\OutputStyle;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\DatabaseRefreshed;
use Illuminate\Database\Migrations\Migrator;
use InvalidArgumentException;
use Phema\Console\SchemaLoad;
use Phema\Console\WipeTarget;
use Phema\Dump\AutoDump;
use Phema\Dump\SchemaFile;
use Phema\Read\ExtensionTables;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * What RefreshDatabaseFromSchema does instead of migrate:fresh, kept out of the
 * test class. Nothing here forces or answers anything, so phema:setup:fresh
 * refuses a test run wherever it would refuse or ask a person.
 *
 * @internal
 */
final readonly class PrepareTestDatabase
{
    private const array OPTIONS = ['--database', '--drop-views', '--drop-types', '--seed', '--seeder'];

    public function __construct(
        private Container $app,
    ) {}

    /**
     * @param  array<array-key, mixed>  $options  What migrate:fresh would get.
     */
    public function from(array $options): void
    {
        $options = array_filter($options, static fn (mixed $value): bool => $value !== null && $value !== false);
        $unknown = array_diff(array_keys($options), self::OPTIONS);

        if ($unknown !== []) {
            throw new InvalidArgumentException(
                'phema:setup:fresh has no equivalent for ['.implode(', ', $unknown).'] from migrateFreshUsing().'
            );
        }

        $file = $this->app->make(SchemaFile::class);

        if (! is_file($file->path())) {
            throw new RuntimeException("Phema schema file [{$file->path()}] is missing. Write it with phema:dump before running the tests.");
        }

        $connection = $options['--database'] ?? null;
        $connection = is_string($connection) ? $connection : null;

        $this->withoutDumps(function () use ($options, $connection): void {
            $database = $connection === null ? [] : ['--database' => $connection];
            $wipes = array_intersect_key($options, ['--drop-views' => true, '--drop-types' => true]);

            $this->keepingReadServer($connection, function () use ($connection, $database, $wipes): void {
                $this->refuseForeignContents($connection, isset($wipes['--drop-views']), isset($wipes['--drop-types']));
                $this->run('phema:setup:fresh', $database + $wipes);
            });

            $seeds = isset($options['--seed']) || isset($options['--seeder']);

            $this->app->make('events')->dispatch(new DatabaseRefreshed($connection, $seeds));

            if ($seeds) {
                $this->run('db:seed', $database + ['--class' => $options['--seeder'] ?? 'Database\\Seeders\\DatabaseSeeder']);
            }
        });
    }

    /**
     * Without a migrations table, migrate:fresh keeps what is there, and this
     * may well not be a test database: a cached configuration ignores the
     * settings of the tests. phema:setup:fresh would drop it all.
     */
    private function refuseForeignContents(?string $connection, bool $views, bool $types): void
    {
        $migrator = $this->app->make(Migrator::class);
        $name = $this->app->make(SchemaLoad::class)->connectionName($connection);

        try {
            // What a lagging read server shows must not decide what is dropped.
            $this->app->make(SchemaLoad::class)->connection($name)->useWriteConnectionWhenReading();

            $exists = false;
            $failure = null;
            // Laravel 12.20 stays on the connection when the closure throws.
            $migrator->usingConnection($connection, function () use ($migrator, &$exists, &$failure): void {
                try {
                    $exists = $migrator->repositoryExists();
                } catch (Throwable $error) {
                    $failure = $error;
                }
            });

            if ($failure !== null) {
                throw $failure;
            }

            if ($exists) {
                return;
            }

            $target = WipeTarget::of($this->app->make(DatabaseManager::class), $name);
            $found = array_filter($target->contents($views, $types, $this->app->make(ExtensionTables::class)));
        } catch (Throwable $error) {
            throw new RuntimeException("Phema could not prepare the test database: {$error->getMessage()}", previous: $error);
        }

        if ($found === []) {
            return;
        }

        $database = $target->database() ?? $target->connection->getDatabaseName();
        $listed = [];

        foreach ($found as $kind => $names) {
            $listed[] = "{$kind} [".implode(', ', array_slice($names, 0, 5)).(count($names) > 5 ? ', ...' : '').']';
        }

        throw new RuntimeException(
            "Phema could not prepare the test database: [{$database}] on the [{$name}] connection has "
            .implode(' and ', $listed).' but no migrations table, '
            .'so it may not be a test database. Nothing was dropped; migrate:fresh would keep all this. '
            ."If it is the test database, for example after a preparation that failed half way, clear it with \"php artisan phema:setup:fresh --database={$name}\". "
            .'A command run by hand does not read phpunit.xml: give it the test settings, for example with --env=testing, '
            .'and check the database it names, since outside production it does not ask. For parallel testing, add --recreate-databases once instead.'
        );
    }

    /**
     * Loading leaves a connection reading from the write server. The tests are
     * to find it as they would after migrate:fresh.
     *
     * @param  Closure(): void  $work
     */
    private function keepingReadServer(?string $connection, Closure $work): void
    {
        $load = $this->app->make(SchemaLoad::class);
        $name = $load->connectionName($connection);
        $before = $this->readsFromWriteServer($load->connection($name));

        try {
            $work();
        } finally {
            $load->connection($name)->useWriteConnectionWhenReading($before);
        }
    }

    /**
     * Whether useWriteConnectionWhenReading() is on. Laravel has no getter for
     * it, so this sees whether a read would ask for the read connection, with a
     * stand-in there that connects to nothing.
     */
    private function readsFromWriteServer(Connection $connection): bool
    {
        $read = $connection->getRawReadPdo();
        $modified = $connection->hasModifiedRecords();
        $asked = new class
        {
            public bool $forReadServer = false;
        };

        // With "sticky", changed records would send the read to the write server too.
        $connection->setRecordModificationState(false);
        $connection->setReadPdo(function () use ($asked): null {
            $asked->forReadServer = true;

            return null;
        });

        try {
            $connection->getReadPdo();
        } finally {
            $connection->setReadPdo($read);
            $connection->setRecordModificationState($modified);
        }

        return ! $asked->forReadServer;
    }

    /**
     * @param  array<array-key, mixed>  $parameters
     */
    private function run(string $command, array $parameters): void
    {
        // A test that mocks the console would otherwise answer for this command.
        /** @var array{concrete: Closure, shared: bool}|null $previous */
        $previous = $this->app->getBindings()[OutputStyle::class] ?? null;
        // One registered with instance() is not among the bindings.
        $instance = $this->app->resolved(OutputStyle::class) && $this->app->isShared(OutputStyle::class)
            ? $this->app->make(OutputStyle::class)
            : null;
        $this->app->offsetUnset(OutputStyle::class);
        $output = new BufferedOutput;

        try {
            $status = $this->app->make(Kernel::class)->call($command, $parameters + ['--no-interaction' => true], $output);
        } finally {
            if ($previous !== null) {
                $this->app->bind(OutputStyle::class, $previous['concrete'], $previous['shared']);
            }

            if ($instance !== null) {
                $this->app->instance(OutputStyle::class, $instance);
            }
        }

        if ($status !== 0) {
            throw new RuntimeException("Phema could not prepare the test database, {$command} failed:\n".trim($output->fetch()));
        }
    }

    /**
     * The schema file describes the application's database, never a test one.
     *
     * @param  Closure(): void  $work
     */
    private function withoutDumps(Closure $work): void
    {
        $config = $this->app->make('config');
        $enabled = $config->get('phema.dumps_enabled');
        $config->set('phema.dumps_enabled', false);

        try {
            // A command the test is running must not dump for this once it ends.
            $this->app->make(AutoDump::class)->unnoticed($work);
        } finally {
            $config->set('phema.dumps_enabled', $enabled);
        }
    }
}
