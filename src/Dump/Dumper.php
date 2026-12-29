<?php

declare(strict_types=1);

namespace Phema\Dump;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Connection;
use Phema\Engines;
use Phema\Read\SchemaReader;
use Phema\Translate\Ignore;
use Phema\Translate\Translation;
use Phema\Translate\Translator;
use UnexpectedValueException;

/**
 * Reads a database and writes the schema file, or nothing at all. It does not
 * look at "dumps_enabled": whoever asks for a dump does that, with Flags.
 */
final readonly class Dumper
{
    public function __construct(
        private Engines $engines,
        private SchemaPrinter $printer,
        private SchemaFile $file,
        private Config $config,
    ) {}

    /**
     * @throws DumpFailed with every problem, leaving the old file.
     */
    public function dump(Connection $connection): Translation
    {
        $database = (new SchemaReader)->read($connection, $this->engines->inspector($connection), $this->migrationsTable());
        $translation = (new Translator)->translate(
            $database, $this->engines->typeMap($connection), $this->ignore(), $connection->getDriverName(),
        );

        if ($translation->problems !== []) {
            throw new DumpFailed($translation, $this->file->displayPath());
        }

        $this->file->write($this->printer->print($translation));

        return $translation;
    }

    private function migrationsTable(): string
    {
        $table = $this->config->get('database.migrations', 'migrations');
        $table = is_array($table) ? $table['table'] ?? 'migrations' : $table;

        return is_string($table) ? $table : 'migrations';
    }

    private function ignore(): Ignore
    {
        $patterns = $this->config->get('phema.ignore', []);

        if (! is_array($patterns) || ! array_is_list($patterns) || array_filter($patterns, is_string(...)) !== $patterns) {
            throw new UnexpectedValueException('The [phema.ignore] configuration value must be a list of strings.');
        }

        return new Ignore($patterns);
    }
}
