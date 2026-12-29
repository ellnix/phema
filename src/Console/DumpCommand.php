<?php

declare(strict_types=1);

namespace Phema\Console;

use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use Phema\Dump\Dumper;
use Phema\Dump\DumpFailed;
use Phema\Dump\SchemaFile;
use Phema\Translate\Translation;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class DumpCommand extends Command
{
    protected $signature = 'phema:dump {--database= : The database connection to use}';

    protected $description = 'Dump the database structure into the PHP schema file';

    public function handle(Dumper $dumper, SchemaFile $file, DatabaseManager $databases): int
    {
        // "off" and "no" from a config file mean what they say.
        if (! filter_var(config('phema.dumps_enabled'), FILTER_VALIDATE_BOOLEAN)) {
            $this->components->info('Dumps are disabled by [phema.dumps_enabled]; nothing was written.');

            return self::SUCCESS;
        }

        try {
            $name = $this->option('database');
            $connection = $databases->connection(is_string($name) ? $name : null);
            $path = $file->path();
            $before = is_file($path) ? hash_file('xxh128', $path) : null;

            $translation = $dumper->dump($connection);
            $display = OutputFormatter::escape($file->displayPath());

            $this->components->info(hash_file('xxh128', $path) === $before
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
        if ($translation->leftOut !== []) {
            $this->line('Left out by "ignore":');

            foreach ($translation->leftOut as $key) {
                $this->line('  '.OutputFormatter::escape(DumpFailed::visible($key)));
            }
        }

        $count = $translation->unprefixedTables;

        if ($count > 0) {
            $this->line("{$count} ".($count === 1 ? 'table' : 'tables')." without the [{$prefix}] prefix ".($count === 1 ? 'is' : 'are').' not in the file.');
        }
    }
}
