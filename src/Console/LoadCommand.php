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
        $schema = $this->schemaFile->load();
        $database = $this->option('database');
        $connection = $this->migrator->resolveConnection(is_string($database) ? $database : null);

        $this->guard($connection, $this->option('force') === true);
        $this->loader->load($connection, $schema);

        $this->components->info('Schema loaded.');

        return self::SUCCESS;
    }

    private function guard(Connection $connection, bool $force): void
    {
        $currentSchema = null;

        if ($connection->getDriverName() === 'pgsql') {
            $currentSchema = $connection->scalar('select current_schema()', [], false);

            if (! is_string($currentSchema)) {
                throw LoadFailed::currentSchema();
            }
        }

        $extensionTables = $this->extensionTables->in($connection);
        $tables = array_values(array_filter(
            $connection->getSchemaBuilder()->getTables($currentSchema),
            static fn (array $table): bool => ! in_array($table['schema_qualified_name'], $extensionTables, true),
        ));

        if (! $force && $tables !== []) {
            throw new DatabaseNotEmpty(array_column($tables, 'schema_qualified_name'));
        }

        $prefix = $connection->getTablePrefix();

        if ($prefix === '') {
            return;
        }

        $unprefixed = array_filter(
            $tables,
            static fn (array $table): bool => ! str_starts_with($table['name'], $prefix),
        );

        if ($unprefixed !== []) {
            $count = count($unprefixed);
            $this->components->info("Left {$count} tables without the [{$prefix}] prefix untouched.");
        }
    }
}
