<?php

declare(strict_types=1);

namespace Phema\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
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

    public function handle(): int
    {
        try {
            $schema = $this->schemaFile->load();
            $database = $this->option('database');
            $connection = $this->migrator->resolveConnection(is_string($database) ? $database : '');
            $beforeTables = $this->guard($connection, $this->option('force') === true);

            [$repositoryExists, $beforeRan] = $this->migrator->usingConnection(
                $connection->getNameWithReadWriteType(),
                function (): array {
                    $repository = $this->migrator->getRepository();
                    $exists = $repository->repositoryExists();

                    return [$exists, $exists ? $repository->getRan() : []];
                },
            );

            $this->loader->load($connection, $schema);

            $created = count(array_diff($this->tableNames($connection), $beforeTables)) - ($repositoryExists ? 0 : 1);
            $afterRan = $this->migrator->usingConnection(
                $connection->getNameWithReadWriteType(),
                fn (): array => $this->migrator->getRepository()->getRan(),
            );
            $recorded = count(array_diff($afterRan, $beforeRan));
            $path = config('phema.schema_file', 'database/schema.php');
            $path = is_string($path) ? $path : 'database/schema.php';

            $this->components->info(sprintf(
                'Loaded [%s]: %d %s created and %d %s recorded.',
                $path,
                $created,
                $created === 1 ? 'table' : 'tables',
                $recorded,
                $recorded === 1 ? 'migration' : 'migrations',
            ));

            return self::SUCCESS;
        } catch (RuntimeException $error) {
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }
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
     * @return list<string>
     */
    private function tableNames(Connection $connection): array
    {
        return array_column($this->tables($connection), 'schema_qualified_name');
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
