<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use RuntimeException;

/**
 * Applies the engine rules from the test design: local runs require SQLite and
 * run reachable engines, CI must name its engines, and a listed engine must
 * be reachable.
 */
final readonly class EngineSelection
{
    /** @var list<string> */
    public const array SUPPORTED = ['sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv'];

    /**
     * @param  array<string, string|false>  $env
     */
    public function __construct(private array $env) {}

    public static function fromEnvironment(): self
    {
        return new self([
            'PHEMA_TEST_ENGINES' => getenv('PHEMA_TEST_ENGINES'),
            'CI' => getenv('CI'),
        ]);
    }

    /**
     * @param  callable(string): ?string  $connectionError  null when reachable
     */
    public function plan(callable $connectionError): EnginePlan
    {
        $requested = $this->requestedEngines();

        if ($requested === null) {
            $sqliteError = $connectionError('sqlite');
            if ($sqliteError !== null) {
                throw new RuntimeException("SQLite is required for the test suite but cannot be opened: {$sqliteError}");
            }

            $run = ['sqlite'];
            $skip = [];

            foreach (self::SUPPORTED as $engine) {
                if ($engine === 'sqlite') {
                    continue;
                }

                $error = $connectionError($engine);
                if ($error === null) {
                    $run[] = $engine;
                } else {
                    $skip[$engine] = "{$engine} is not reachable: {$error}. {$this->remedy($engine, $error)}";
                }
            }

            return new EnginePlan($run, $skip);
        }

        foreach ($requested as $engine) {
            $error = $connectionError($engine);
            if ($error !== null) {
                throw new RuntimeException("PHEMA_TEST_ENGINES requires the {$engine} engine, but it cannot be reached: {$error}");
            }
        }

        return new EnginePlan($requested, []);
    }

    /**
     * Starting a server helps only where PHP has what it takes to talk to it.
     */
    private function remedy(string $engine, string $error): string
    {
        if (str_contains($error, 'could not find driver')) {
            $extension = $engine === 'mariadb' ? 'mysql' : $engine;

            return "Install the PHP extension pdo_{$extension}.";
        }

        if (str_contains($error, 'requires the Microsoft ODBC Driver')) {
            return 'Install msodbcsql18, which pdo_sqlsrv does not bring.';
        }

        $service = match ($engine) {
            'pgsql' => 'postgres',
            'sqlsrv' => 'sqlserver',
            default => $engine,
        };

        return "Start it with: docker compose up -d --wait {$service}";
    }

    /**
     * @return list<string>|null
     */
    private function requestedEngines(): ?array
    {
        $raw = $this->env['PHEMA_TEST_ENGINES'] ?? false;

        if ($raw === false) {
            if ($this->ci()) {
                throw new RuntimeException('PHEMA_TEST_ENGINES must be set when CI is set.');
            }

            return null;
        }

        $names = array_values(array_filter(
            array_map(static fn (string $engine): string => trim($engine), explode(',', $raw)),
            static fn (string $engine): bool => $engine !== '',
        ));

        if ($names === []) {
            throw new RuntimeException('PHEMA_TEST_ENGINES is set but lists no engines.');
        }

        foreach ($names as $engine) {
            if (! in_array($engine, self::SUPPORTED, true)) {
                throw new RuntimeException("Unknown engine [{$engine}] in PHEMA_TEST_ENGINES.");
            }
        }

        return array_values(array_unique($names));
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
