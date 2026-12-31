<?php

declare(strict_types=1);

namespace Phema\Console;

use Illuminate\Console\Command;
use Phema\Dump\SchemaFile;
use Phema\SessionSettings;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

final class LoadCommand extends Command
{
    protected $signature = 'phema:load
                {--database= : The database connection to use}
                {--force : Load even when the database already contains tables}';

    protected $description = 'Load the PHP schema into the database';

    public function handle(SchemaFile $file, SchemaLoad $load): int
    {
        try {
            $schema = $file->load();
        } catch (RuntimeException $error) {
            $this->components->error($error->getMessage(), OutputInterface::VERBOSITY_QUIET);

            return self::FAILURE;
        }

        $connection = $load->connection($load->connectionName($this->option('database')));

        // The guard and the count read names too. The setup commands leave this to
        // Laravel's db:wipe and migrate, which they cannot do without.
        $loaded = SessionSettings::fetching($connection, fn (): bool => $load->run(
            $connection, $schema, $this->components, $this->option('force') === true,
        ));

        return $loaded ? self::SUCCESS : self::FAILURE;
    }
}
