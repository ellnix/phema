<?php

declare(strict_types=1);

namespace Phema\Console;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Phema\Dump\SchemaFile;
use RuntimeException;

final class SetupCommand extends Command
{
    use ConfirmableTrait, SetsUpDatabase;

    protected $signature = 'phema:setup
                {--database= : The database connection to use}
                {--force : Load even when the database already contains tables, and do not ask in production; nothing is dropped}';

    protected $description = 'Load the PHP schema into the database and run the pending migrations';

    public function handle(SchemaFile $file, SchemaLoad $load): int
    {
        // Asked first, so that nobody ends up loaded but not migrated.
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        try {
            $schema = $file->load();
        } catch (RuntimeException $error) {
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }

        $name = $load->connectionName($this->option('database'));

        if (! $this->ensureDatabase($name)) {
            return self::FAILURE;
        }

        return $this->loadAndMigrate($load, $name, $schema, $this->option('force') === true);
    }
}
