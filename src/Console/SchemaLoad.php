<?php

declare(strict_types=1);

namespace Phema\Console;

use Illuminate\Console\View\Components\Factory;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\ConfigurationUrlParser;
use Phema\Dump\SchemaFile;
use Phema\Load\DatabaseNotEmpty;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\PhemaSchema;
use Phema\Read\ExtensionTables;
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
     * Why the setup commands cannot know which server they would work on. Laravel
     * picks from a list on every connect, so one step may reach another server
     * than the last. Several read servers under a plain name are fine: what the
     * commands do there goes to the write server.
     */
    public function severalServers(string $name): ?string
    {
        [$base, $type] = explode('::', $name, 2) + [1 => null];
        /** @var array<string, mixed>|null $settings */
        $settings = config("database.connections.{$base}");

        if ($settings === null) {
            return null;
        }

        $config = (new ConfigurationUrlParser)->parseConfiguration($settings);
        // Without "read", Laravel ignores "write" as well. A plain PostgreSQL
        // name also reaches the "direct" endpoint, if there is one.
        $types = match (true) {
            $type === 'direct' => ['direct'],
            $type !== null => isset($config['read']) ? [$type] : [null],
            default => [isset($config['read']) ? 'write' : null, ...(($config['driver'] ?? null) === 'pgsql' && ! empty($config['direct']) ? ['direct'] : [])],
        };

        foreach ($types as $key) {
            $override = $key === null ? [] : (array) ($config[$key] ?? []);
            $entries = isset($override[0]) ? array_values($override) : [$override];
            $hosts = (array) (((array) $entries[0])['host'] ?? $config['host'] ?? []);

            if (count($entries) > 1 || count(array_unique($hosts, SORT_REGULAR)) > 1) {
                return "The [{$name}] connection can reach more than one server"
                    .($key === null ? '' : " through \"{$key}\"").', and Laravel picks one at random on each connect. '
                    .'Use a connection with a single server.';
            }
        }

        return null;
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
     */
    public function run(
        Connection $connection,
        PhemaSchema $schema,
        Factory $components,
        bool $ignoreTables,
        string $override = '--force',
        bool $afterWipe = false,
    ): bool {
        try {
            $beforeTables = $this->guard($connection, $ignoreTables, $override, $components);
            $beforeRan = $this->ran($connection);

            $this->loader->load($connection, $schema);
        } catch (DatabaseNotEmpty|LoadFailed $error) {
            // Shown with --quiet too.
            $message = $afterWipe && $error instanceof LoadFailed ? $error->reason : $error->getMessage();
            $components->error($message, OutputInterface::VERBOSITY_QUIET);

            return false;
        }

        $created = count(array_diff($this->loadedTables($connection), $beforeTables));
        $recorded = count(array_diff($this->ran($connection), $beforeRan));

        $components->info(sprintf(
            'Loaded [%s]: %d %s created and %d %s recorded.',
            $this->schemaFile->displayPath(),
            $created,
            $created === 1 ? 'table' : 'tables',
            $recorded,
            $recorded === 1 ? 'migration' : 'migrations',
        ));

        return true;
    }

    /**
     * @return list<string>
     */
    private function ran(Connection $connection): array
    {
        return $this->migrator->usingConnection($connection->getNameWithReadWriteType(), function (): array {
            $repository = $this->migrator->getRepository();

            return $repository->repositoryExists() ? array_values($repository->getRan()) : [];
        });
    }

    /**
     * @return list<string>
     */
    private function guard(Connection $connection, bool $ignoreTables, string $override, Factory $components): array
    {
        $tables = $this->tables($connection);
        $names = array_column($tables, 'schema_qualified_name');

        if (! $ignoreTables && $tables !== []) {
            throw new DatabaseNotEmpty($names, $override);
        }

        $prefix = $connection->getTablePrefix();

        if ($prefix !== '') {
            $unprefixed = array_filter(
                $tables,
                static fn (array $table): bool => ! str_starts_with($table['name'], $prefix),
            );
            $count = count($unprefixed);

            if ($count > 0) {
                $noun = $count === 1 ? 'table' : 'tables';
                $components->info("Left {$count} {$noun} without the [{$prefix}] prefix untouched.");
            }
        }

        return $names;
    }

    /**
     * The migrations table is not part of the file, so it does not count.
     *
     * @return list<string>
     */
    private function loadedTables(Connection $connection): array
    {
        $configured = config('database.migrations');
        $configured = is_array($configured) ? ($configured['table'] ?? null) : $configured;
        $parts = explode('.', is_string($configured) ? $configured : 'migrations');
        $name = $connection->getTablePrefix().array_pop($parts);
        $schema = array_pop($parts);

        return array_column(array_filter(
            $this->tables($connection),
            static fn (array $table): bool => $table['name'] !== $name || ($schema !== null && $table['schema'] !== $schema),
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
                throw LoadFailed::currentSchema();
            }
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
