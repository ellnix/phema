<?php

declare(strict_types=1);

namespace Phema\Console;

use Illuminate\Console\Command;
use Phema\Dump\SchemaFile;
use RuntimeException;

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
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }

        $connection = $load->connection($load->connectionName($this->option('database')));

        return $load->run($connection, $schema, $this->option('force') === true, $this->components)
            ? self::SUCCESS
            : self::FAILURE;
    }
}
