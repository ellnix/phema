<?php

declare(strict_types=1);

namespace Phema\Console;

use Closure;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Str;
use Phema\Dump\SchemaFile;
use Phema\LaravelCleanup;
use Phema\Load\DatabaseNotEmpty;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\PhemaSchema;
use Phema\Read\ExtensionTables;
use Phema\ServerNames;
use Phema\SessionSettings;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * What every command that loads the schema file has in common: the connection,
 * the guard and what is said about the outcome.
 */
final readonly class SchemaLoad
{
    public function __construct(
        private Migrator $migrator,
        private ConnectionResolverInterface $connections,
        private Loader $loader,
        private SchemaFile $schemaFile,
        private ExtensionTables $extensionTables,
    ) {}

    /**
     * Named explicitly: without a name the migrator would fall back to the
     * connection it used last, which need not be the default any more.
     */
    public function connectionName(mixed $option): string
    {
        return is_string($option) && $option !== '' ? $option : (string) $this->connections->getDefaultConnection();
    }

    /**
     * Why the setup commands cannot go through this connection, knowable before
     * anything is done with it.
     */
    public function refusal(string $name): ?string
    {
        return $this->severalServers($name) ?? $this->migratesElsewhere($name);
    }

    /**
     * Why the setup commands cannot know which server they would work on. Laravel
     * picks from a list on every connect, so one step may reach another server
     * than the last. Several read servers under a plain name are fine: what the
     * commands do there goes to the write server.
     */
    private function severalServers(string $name): ?string
    {
        [$base, $type] = [Str::before($name, '::'), str_contains($name, '::') ? Str::after($name, '::') : null];
        $config = $this->settings($base);
        // Without "read", Laravel ignores "write" as well. A plain PostgreSQL
        // name also reaches the "direct" endpoint, if there is one.
        $types = match (true) {
            $type === 'direct' => ['direct'],
            $type !== null => isset($config['read']) ? [$type] : [null],
            default => [isset($config['read']) ? 'write' : null, ...(($config['driver'] ?? null) === 'pgsql' && ! empty($config['direct']) ? ['direct'] : [])],
        };

        foreach ($types as $key) {
            $entries = $this->entries($config, $key);
            $hosts = (array) (((array) $entries[0])['host'] ?? $config['host'] ?? []);

            if (count($entries) > 1 || count(array_unique($hosts, SORT_REGULAR)) > 1) {
                return "The [{$name}] connection can reach more than one server"
                    .($key === null ? '' : " through \"{$key}\"").', and Laravel picks one at random on each connect. '
                    .'Use a connection with a single server.';
            }
        }

        return null;
    }

    /**
     * Some Laravel releases run a migration on the plain name although "::read"
     * was asked for, which would set up two databases.
     */
    private function migratesElsewhere(string $name): ?string
    {
        [$base, $type] = [Str::before($name, '::'), str_contains($name, '::') ? Str::after($name, '::') : null];
        $config = $this->settings($base);

        if ($type !== 'read' || ! isset($config['read'])) {
            return null;
        }

        $read = $this->server($config, $this->entries($config, 'read')[0]);

        foreach ($this->entries($config, 'write') as $write) {
            if ($this->server($config, $write) !== $read) {
                return "Migrations of [{$name}] may run on the write server of [{$base}], which is configured differently. "
                    ."Use [{$base}], without \"::read\".";
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed> Empty for an unknown connection, which fails when used.
     */
    private function settings(string $base): array
    {
        /** @var array<string, mixed>|null $settings */
        $settings = config("database.connections.{$base}");

        return $settings === null ? [] : (new ConfigurationUrlParser)->parseConfiguration($settings);
    }

    /**
     * The overrides under "read", "write" or "direct", one for each server listed.
     *
     * @param  array<string, mixed>  $config
     * @return non-empty-list<array<array-key, mixed>>
     */
    private function entries(array $config, ?string $key): array
    {
        $override = $key === null ? [] : (array) ($config[$key] ?? []);

        return isset($override[0]) ? array_map(static fn (mixed $entry): array => (array) $entry, array_values($override)) : [$override];
    }

    /**
     * The settings that decide which database is reached.
     *
     * @param  array<string, mixed>  $config
     * @param  array<array-key, mixed>  $override
     * @return list<string>
     */
    private function server(array $config, array $override): array
    {
        $merged = array_replace($config, $override);

        return array_map(
            static fn (string $key): string => (string) json_encode((array) ($merged[$key] ?? [])),
            ['host', 'port', 'unix_socket', 'database', 'username', 'search_path', 'schema'],
        );
    }

    public function connection(string $name): Connection
    {
        return $this->migrator->resolveConnection($name);
    }

    /**
     * Returns false when the guard refused or the load failed; the reason has
     * been printed.
     *
     * @param  string  $override  The option that skips the guard in the command that was run.
     * @param  bool  $afterWipe  Advising to start over would name the command that is failing.
     * @param  ?Closure(): void  $commit  Ends a transaction that the caller began, before success is said.
     */
    public function run(
        Connection $connection,
        PhemaSchema $schema,
        Factory $components,
        bool $ignoreTables,
        string $override = '--force',
        bool $afterWipe = false,
        ?Closure $commit = null,
    ): bool {
        // A read server may lag behind, and Laravel 12 asks it whether a table exists.
        // Left set for the rest of the process, so that migrate has it too: it only
        // moves reads to the write server.
        $connection->useWriteConnectionWhenReading();

        // The guard and the count read names. What Laravel runs after this, its
        // migrate, keeps the application's attributes.
        try {
            return SessionSettings::fetching($connection, function () use ($connection, $schema, $components, $ignoreTables, $override, $commit): bool {
                $names = new ServerNames($connection);
                $beforeTables = $this->guard($names, $ignoreTables, $override, $components);
                $beforeRan = $this->ran($connection);

                $this->loader->load($connection, $schema);

                $created = count(array_diff($this->loadedTables($names), $beforeTables));
                $recorded = count(array_diff($this->ran($connection), $beforeRan));

                if ($commit !== null) {
                    $commit();
                }

                $components->info(sprintf(
                    'Loaded [%s]: %d %s created and %d %s recorded.',
                    $this->schemaFile->displayPath(),
                    $created,
                    $created === 1 ? 'table' : 'tables',
                    $recorded,
                    $recorded === 1 ? 'migration' : 'migrations',
                ));

                return true;
            });
        } catch (DatabaseNotEmpty|LoadFailed $error) {
            // Shown with --quiet too.
            $message = $afterWipe && $error instanceof LoadFailed ? $error->reason : $error->getMessage();
            $components->error($message, OutputInterface::VERBOSITY_QUIET);

            return false;
        }
    }

    /**
     * @return list<string>
     */
    private function ran(Connection $connection): array
    {
        $ran = [];

        LaravelCleanup::around(
            fn (Closure $callback): mixed => $this->migrator->usingConnection($connection->getNameWithReadWriteType(), $callback),
            function () use (&$ran): void {
                $repository = $this->migrator->getRepository();
                $ran = $repository->repositoryExists() ? array_values($repository->getRan()) : [];
            },
        );

        return $ran;
    }

    /**
     * @return list<string>
     */
    private function guard(ServerNames $names, bool $ignoreTables, string $override, Factory $components): array
    {
        $connection = $names->connection;
        $tables = $this->tables($connection);
        $present = array_column($tables, 'schema_qualified_name');

        if (! $ignoreTables && $tables !== []) {
            throw new DatabaseNotEmpty($present, $override);
        }

        $prefix = $connection->getTablePrefix();

        if ($prefix !== '') {
            $unprefixed = array_filter(
                $tables,
                static fn (array $table): bool => $names->unprefixed($table['name'], $prefix) === null,
            );
            $count = count($unprefixed);

            if ($count > 0) {
                $noun = $count === 1 ? 'table' : 'tables';
                $components->info("Left {$count} {$noun} without the [{$prefix}] prefix untouched.");
            }
        }

        return $present;
    }

    /**
     * The migrations table is not part of the file, so it does not count.
     *
     * @return list<string>
     */
    private function loadedTables(ServerNames $names): array
    {
        $connection = $names->connection;
        $configured = config('database.migrations');
        $configured = is_array($configured) ? ($configured['table'] ?? null) : $configured;
        $parts = explode('.', is_string($configured) ? $configured : 'migrations');
        $name = $connection->getTablePrefix().array_pop($parts);
        $schema = array_pop($parts);

        return array_column(array_filter(
            $this->tables($connection),
            static fn (array $table): bool => ! $names->same($table['name'], $name)
                || ($schema !== null && ! $names->same((string) $table['schema'], $schema)),
        ), 'schema_qualified_name');
    }

    /**
     * @return list<array{name: string, schema: string|null, schema_qualified_name: string}>
     */
    private function tables(Connection $connection): array
    {
        $driver = $connection->getDriverName();
        $schema = null;

        if ($driver === 'pgsql') {
            $schema = $connection->scalar('select current_schema()', [], false);

            if (! is_string($schema)) {
                throw LoadFailed::currentSchema('PostgreSQL', 'current_schema()');
            }
        } elseif ($driver === 'sqlsrv') {
            // Also refuses, before the guard says anything, what is never loaded into.
            $schema = $this->loader->currentSqlServerSchema($connection);
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            $schema = $connection->getDatabaseName();
        }

        $extensionTables = $this->extensionTables->in($connection);

        return array_values(array_filter(
            $connection->getSchemaBuilder()->getTables($schema),
            static fn (array $table): bool => ! in_array($table['schema_qualified_name'], $extensionTables, true),
        ));
    }
}
