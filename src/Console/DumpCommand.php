<?php

declare(strict_types=1);

namespace Phema\Console;

use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use Phema\Dump\Dumper;
use Phema\Dump\DumpFailed;
use Phema\Dump\DumpSummary;
use Phema\Dump\SchemaFile;
use Phema\Flags;
use Phema\Translate\Translation;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class DumpCommand extends Command
{
    protected $signature = 'phema:dump {--database= : The database connection to use}';

    protected $description = 'Dump the database structure into the PHP schema file';

    public function handle(Dumper $dumper, SchemaFile $file, DatabaseManager $databases, Flags $flags): int
    {
        try {
            if (! $flags->isOn('phema.dumps_enabled')) {
                $this->components->info('Dumps are disabled by [phema.dumps_enabled]; nothing was written.');

                return self::SUCCESS;
            }

            $name = $this->option('database');
            $connection = $databases->connection(is_string($name) ? $name : null);
            $before = $file->hash();

            $translation = $dumper->dump($connection);
            $display = OutputFormatter::escape($file->displayPath());

            $this->components->info($file->hash() === $before
                ? "[{$display}] is already up to date."
                : "Schema dumped to [{$display}].");
            $this->summarize($translation, $connection->getTablePrefix());

            return self::SUCCESS;
        } catch (DumpFailed $failure) {
            // Line by line: the report is a table, which the components would reflow.
            $this->output->writeln(OutputFormatter::escape($failure->getMessage()));
            $this->summarize($failure->translation, $connection->getTablePrefix());
        } catch (RuntimeException|InvalidArgumentException $error) {
            $this->components->error(OutputFormatter::escape($error->getMessage()));
        }

        return self::FAILURE;
    }

    private function summarize(Translation $translation, string $prefix): void
    {
        foreach (DumpSummary::lines($translation, $prefix) as $line) {
            $this->line($line);
        }
    }
}
