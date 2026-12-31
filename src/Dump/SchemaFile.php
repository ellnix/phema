<?php

declare(strict_types=1);

namespace Phema\Dump;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use ParseError;
use Phema\PhemaSchema;
use RuntimeException;
use Throwable;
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

            if ($tokens === [] || ! is_array($tokens[0]) || $tokens[0][0] !== T_OPEN_TAG) {
                throw new RuntimeException("Phema generated a schema file without a PHP opening tag for [{$path}]; the existing file was not changed.");
            }
        } catch (ParseError $error) {
            throw new RuntimeException("Phema generated invalid PHP for [{$path}]; the existing file was not changed.", 0, $error);
        }

        if ($this->files->isFile($path) && $this->files->get($path) === $php) {
            return false;
        }

        $directory = dirname($path);

        if (! $this->files->isDirectory($directory)
            && ! $this->files->makeDirectory($directory, 0755, true)) {
            throw new RuntimeException("Could not create the schema file directory [{$directory}]; the existing file was not changed.");
        }

        $permissions = $this->files->isFile($path) ? fileperms($path) : false;
        $mode = $permissions === false ? 0644 : $permissions & 0777;

        $this->replace($path, $php, $mode);

        return true;
    }

    /**
     * Filesystem::replace() does not check its write, so a short write could
     * otherwise replace a good schema with a partial one.
     */
    private function replace(string $path, string $php, int $mode): void
    {
        clearstatcache(true, $path);
        $resolvedTarget = realpath($path);
        $directory = realpath(dirname($resolvedTarget === false ? $path : $resolvedTarget));

        if ($directory === false) {
            throw new RuntimeException("Could not resolve the schema file directory for [{$path}]; the existing file was not changed.");
        }

        $target = $directory.DIRECTORY_SEPARATOR.basename($resolvedTarget === false ? $path : $resolvedTarget);

        if ($resolvedTarget !== false && (($mode & 0222) === 0 || ! is_writable($target))) {
            throw new RuntimeException("Phema schema file [{$path}] is not writable; the existing file was not changed.");
        }

        $temporary = @tempnam($directory, basename($target));

        if ($temporary === false || dirname($temporary) !== $directory) {
            if ($temporary !== false) {
                @unlink($temporary);
            }

            throw new RuntimeException("Could not create a temporary schema file beside [{$path}]; the existing file was not changed.");
        }

        try {
            if (! @chmod($temporary, $mode)) {
                throw new RuntimeException("Could not set permissions on the temporary schema file for [{$path}]; the existing file was not changed.");
            }

            $written = @$this->files->put($temporary, $php);

            if ($written !== strlen($php)) {
                throw new RuntimeException("Could not write the complete schema file [{$path}]; the existing file was not changed.");
            }

            if (! @rename($temporary, $target)) {
                throw new RuntimeException("Could not replace the schema file [{$path}]; the existing file was not changed.");
            }

            $this->forgetCompiled($target);
        } catch (Throwable $error) {
            @unlink($temporary);

            throw $error;
        }
    }

    private function forgetCompiled(string $path): void
    {
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }

    public function load(): PhemaSchema
    {
        $path = $this->path();

        if (! $this->files->isFile($path)) {
            throw new RuntimeException("Phema schema file [{$path}] is missing or is not a file.");
        }

        // A dry run is decided by the file's text, so that is what has to be run,
        // not an older copy that opcache keeps.
        $this->forgetCompiled($path);

        try {
            $schema = (static fn (): mixed => require $path)();
        } catch (ParseError $error) {
            throw new RuntimeException("Phema schema file [{$path}] is not valid PHP: {$error->getMessage()} on line {$error->getLine()}.", 0, $error);
        }

        if (! $schema instanceof PhemaSchema) {
            throw new UnexpectedValueException('Phema schema file ['.$path.'] must return an instance of ['.PhemaSchema::class.'].');
        }

        return $schema;
    }

    public function source(): string
    {
        return $this->files->get($this->path());
    }

    /**
     * Changes when the content does; null while there is no file.
     */
    public function hash(): ?string
    {
        $path = $this->path();

        return $this->files->isFile($path) ? ($this->files->hash($path, 'xxh128') ?: null) : null;
    }

    /**
     * The path as a message shows it: from the application's base, if inside.
     */
    public function displayPath(): string
    {
        return Str::after($this->path(), $this->app->basePath().DIRECTORY_SEPARATOR);
    }

    public function path(): string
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
