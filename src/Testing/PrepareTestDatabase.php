<?php

declare(strict_types=1);

namespace Phema\Testing;

use Closure;
use Illuminate\Console\OutputStyle;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\DatabaseRefreshed;
use InvalidArgumentException;
use Phema\Dump\AutoDump;
use Phema\Dump\SchemaFile;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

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

        $this->withoutDumps(function () use ($options): void {
            $database = isset($options['--database']) ? ['--database' => $options['--database']] : [];

            $this->run('phema:setup:fresh', $database + array_intersect_key($options, ['--drop-views' => true, '--drop-types' => true]));

            $seeds = isset($options['--seed']) || isset($options['--seeder']);
            $connection = $database['--database'] ?? null;

            $this->app->make('events')->dispatch(new DatabaseRefreshed(is_string($connection) ? $connection : null, $seeds));

            if ($seeds) {
                $this->run('db:seed', $database + ['--class' => $options['--seeder'] ?? 'Database\\Seeders\\DatabaseSeeder']);
            }
        });
    }

    /**
     * @param  array<array-key, mixed>  $parameters
     */
    private function run(string $command, array $parameters): void
    {
        // A test that mocks the console would otherwise answer for this command.
        /** @var array{concrete: Closure, shared: bool}|null $previous */
        $previous = $this->app->getBindings()[OutputStyle::class] ?? null;
        $this->app->offsetUnset(OutputStyle::class);
        $output = new BufferedOutput;

        try {
            $status = $this->app->make(Kernel::class)->call($command, $parameters + ['--no-interaction' => true], $output);
        } finally {
            if ($previous !== null) {
                $this->app->bind(OutputStyle::class, $previous['concrete'], $previous['shared']);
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
