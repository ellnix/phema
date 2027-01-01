<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use InvalidArgumentException;
use RuntimeException;

/**
 * The versions this test run expects from its environment.
 */
final readonly class VersionExpectations
{
    /**
     * @param  array<string, string|false>  $env
     */
    public function __construct(private array $env) {}

    public static function fromEnvironment(): self
    {
        return new self([
            'CI' => getenv('CI'),
            'PHEMA_EXPECTED_LARAVEL' => getenv('PHEMA_EXPECTED_LARAVEL'),
            'PHEMA_EXPECTED_SERVER_VERSION' => getenv('PHEMA_EXPECTED_SERVER_VERSION'),
            'PHEMA_EXPECTED_MYSQL' => getenv('PHEMA_EXPECTED_MYSQL'),
            'PHEMA_EXPECTED_MARIADB' => getenv('PHEMA_EXPECTED_MARIADB'),
            'PHEMA_EXPECTED_PGSQL' => getenv('PHEMA_EXPECTED_PGSQL'),
            'PHEMA_EXPECTED_SQLSRV' => getenv('PHEMA_EXPECTED_SQLSRV'),
            'PHEMA_EXPECTED_LOWER_CASE_TABLE_NAMES' => getenv('PHEMA_EXPECTED_LOWER_CASE_TABLE_NAMES'),
        ]);
    }

    public function laravelMajor(): ?string
    {
        return $this->value(['PHEMA_EXPECTED_LARAVEL'], $this->ci());
    }

    /**
     * Set where a job depends on the setting, so that it cannot pass on a server
     * that was started without it.
     */
    public function lowerCaseTableNames(): ?string
    {
        return $this->value(['PHEMA_EXPECTED_LOWER_CASE_TABLE_NAMES'], false);
    }

    public function serverVersion(string $engine): ?string
    {
        $key = match ($engine) {
            'mysql' => 'PHEMA_EXPECTED_MYSQL',
            'mariadb' => 'PHEMA_EXPECTED_MARIADB',
            'pgsql' => 'PHEMA_EXPECTED_PGSQL',
            'sqlsrv' => 'PHEMA_EXPECTED_SQLSRV',
            'sqlite' => null,
            default => throw new InvalidArgumentException("Unknown engine [{$engine}]."),
        };

        if ($key === null) {
            return null;
        }

        return $this->value([$key, 'PHEMA_EXPECTED_SERVER_VERSION'], $this->ci());
    }

    /**
     * @param  list<string>  $keys
     */
    private function value(array $keys, bool $required): ?string
    {
        foreach ($keys as $key) {
            $raw = $this->env[$key] ?? false;
            if ($raw !== false && trim($raw) !== '') {
                return trim($raw);
            }
        }

        if ($required) {
            throw new RuntimeException(implode(' or ', $keys).' must be set when CI is set.');
        }

        return null;
    }

    private function ci(): bool
    {
        $raw = $this->env['CI'] ?? false;

        if ($raw === false) {
            return false;
        }

        return ! in_array(strtolower($raw), ['', '0', 'false', 'no'], true);
    }
}
