<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use RuntimeException;

/**
 * Evaluates config/phema.php with temporary environment values.
 */
final class ConfigFile
{
    /**
     * @param  array<string, string|null>  $environment
     * @return array<array-key, mixed>
     */
    public static function load(array $environment): array
    {
        $previous = [];

        foreach ($environment as $key => $value) {
            $previous[$key] = [
                'putenv' => getenv($key),
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
            ];
            self::set($key, $value);
        }

        try {
            $config = require dirname(__DIR__, 2).'/config/phema.php';

            if (! is_array($config)) {
                throw new RuntimeException('config/phema.php must return an array.');
            }

            return $config;
        } finally {
            foreach ($previous as $key => $values) {
                self::set($key, $values['putenv'] === false ? null : $values['putenv']);
                if ($values['env'] === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $values['env'];
                }
                if ($values['server'] === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $values['server'];
                }
            }
        }
    }

    private static function set(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);

            return;
        }

        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}
