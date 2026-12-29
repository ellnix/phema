<?php

declare(strict_types=1);

namespace Phema\Dump;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use ParseError;
use Phema\PhemaSchema;
use RuntimeException;
use UnexpectedValueException;

/**
 * Owns the schema file's location and protects the last good file on writes.
 */
final readonly class SchemaFile
{
    public function __construct(
        private Filesystem $files,
        private Config $config,
        private Application $app,
    ) {}

    /**
     * Returns whether the file changed.
     */
    public function write(string $php): bool
    {
        $path = $this->path();

        try {
            $tokens = token_get_all($php, TOKEN_PARSE);
        } catch (ParseError $error) {
            throw new RuntimeException("Phema generated invalid PHP for [{$path}]; the existing file was not changed.", 0, $error);
        }

        if ($this->files->isFile($path) && $this->files->get($path) === $php) {
            return false;
        }

        $directory = dirname($path);

        if (! $this->files->isDirectory($directory)) {
            $this->files->makeDirectory($directory, 0755, true);
        }

        $permissions = $this->files->isFile($path) ? fileperms($path) : false;
        $mode = $permissions === false ? 0644 : $permissions & 0777;

        $this->files->replace($path, $php, $mode);

        return true;
    }

    public function load(): PhemaSchema
    {
        $path = $this->path();

        if (! $this->files->isFile($path)) {
            throw new RuntimeException("Phema schema file [{$path}] is missing or is not a file.");
        }

        $schema = (static fn (): mixed => require $path)();

        if (! $schema instanceof PhemaSchema) {
            throw new UnexpectedValueException('Phema schema file ['.$path.'] must return an instance of ['.PhemaSchema::class.'].');
        }

        return $schema;
    }

    private function path(): string
    {
        $path = $this->config->get('phema.schema_file', 'database/schema.php');

        if (! is_string($path) || $path === '') {
            throw new UnexpectedValueException('The [phema.schema_file] configuration value must be a non-empty string.');
        }

        if (preg_match('/^(?:[A-Za-z]:[\\\\\/]|[\\\\\/])/', $path) === 1) {
            return $path;
        }

        return $this->app->basePath($path);
    }
}
