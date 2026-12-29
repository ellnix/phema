<?php

declare(strict_types=1);

namespace Phema\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Migrations\Migrator;
use Phema\Dump\SchemaFile;
use Phema\Load\DatabaseNotEmpty;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\Read\ExtensionTables;
use RuntimeException;

final class LoadCommand extends Command
{
    protected $signature = 'phema:load
                {--database= : The database connection to use}
                {--force : Load even when the database already contains tables}';

    protected $description = 'Load the PHP schema into the database';

    public function __construct(
        private readonly Migrator $migrator,
        private readonly Loader $loader,
        private readonly SchemaFile $schemaFile,
        private readonly ExtensionTables $extensionTables,
    ) {
        parent::__construct();
    }

    public function handle(ConnectionResolverInterface $connections): int
    {
        try {
            $schema = $this->schemaFile->load();
        } catch (RuntimeException $error) {
            return $this->fails($error);
        }

        // The migrator would fall back to the connection it used last, which need not be the default any more.
        $database = $this->option('database');
        $connection = $this->migrator->resolveConnection(
            is_string($database) && $database !== '' ? $database : $connections->getDefaultConnection(),
        );

        try {
            $beforeTables = $this->guard($connection, $this->option('force') === true);
            $beforeRan = $this->ran($connection);

            $this->loader->load($connection, $schema);
        } catch (DatabaseNotEmpty|LoadFailed $error) {
            return $this->fails($error);
        }

        $created = count(array_diff($this->loadedTables($connection), $beforeTables));
        $recorded = count(array_diff($this->ran($connection), $beforeRan));

        $this->components->info(sprintf(
            'Loaded [%s]: %d %s created and %d %s recorded.',
            $this->schemaFile->displayPath(),
            $created,
            $created === 1 ? 'table' : 'tables',
            $recorded,
            $recorded === 1 ? 'migration' : 'migrations',
        ));

        return self::SUCCESS;
    }

    private function fails(RuntimeException $error): int
    {
        $this->components->error($error->getMessage());

        return self::FAILURE;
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
    private function guard(Connection $connection, bool $force): array
    {
        $tables = $this->tables($connection);
        $names = array_column($tables, 'schema_qualified_name');

        if (! $force && $tables !== []) {
            throw new DatabaseNotEmpty($names);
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
                $this->components->info("Left {$count} {$noun} without the [{$prefix}] prefix untouched.");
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
