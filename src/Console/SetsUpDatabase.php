<?php

declare(strict_types=1);

namespace Phema\Console;

use Phema\PhemaSchema;

/**
 * The steps phema:setup and phema:setup:fresh share.
 */
trait SetsUpDatabase
{
    private function ensureDatabase(string $name): bool
    {
        return $this->call(EnsureDatabase::class, array_filter([
            '--database' => $name,
            '--force' => $this->option('force'),
        ])) === self::SUCCESS;
    }

    private function loadAndMigrate(SchemaLoad $load, string $name, PhemaSchema $schema, bool $force): int
    {
        if (! $load->run($load->connection($name), $schema, $force, $this->components)) {
            return self::FAILURE;
        }

        return $this->call('migrate', [
            '--database' => $name,
            '--force' => true,
            // With no migration recorded, migrate would load database/schema/*.sql over
            // what was just loaded. A directory is never a file, so it finds none.
            '--schema-path' => __DIR__,
        ]);
    }
}
