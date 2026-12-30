<?php

declare(strict_types=1);

namespace Phema\Console;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Phema\Dump\SchemaFile;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

final class SetupCommand extends Command
{
    use ConfirmableTrait, SetsUpDatabase;

    protected $signature = 'phema:setup
                {--database= : The database connection to use}
                {--force : Do not ask in production, and create a missing database without asking}
                {--ignore-existing-tables : Load even when the database already contains tables; nothing is dropped}';

    protected $description = 'Load the PHP schema into the database and run the pending migrations';

    public function handle(SchemaFile $file, SchemaLoad $load): int
    {
        $name = $load->connectionName($this->option('database'));
        $ambiguous = $load->severalServers($name);

        if ($ambiguous !== null) {
            $this->components->error(OutputFormatter::escape("{$ambiguous} Nothing was changed."), OutputInterface::VERBOSITY_QUIET);

            return self::FAILURE;
        }

        // Asked first, so that nobody ends up loaded but not migrated.
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        try {
            $schema = $file->load();
        } catch (RuntimeException $error) {
            $this->components->error($error->getMessage(), OutputInterface::VERBOSITY_QUIET);

            return self::FAILURE;
        }

        if (! $this->ensureDatabase($name)) {
            return self::FAILURE;
        }

        $ignoreTables = $this->option('ignore-existing-tables') === true;

        return $this->loadAndMigrate($load, $name, $schema, $ignoreTables);
    }
}
