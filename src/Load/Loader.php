<?php

declare(strict_types=1);

namespace Phema\Load;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Blueprint;
use Phema\MySqlTransport;
use Phema\PhemaSchema;
use Throwable;

final readonly class Loader
{
    public function __construct(
        private Migrator $migrator,
    ) {}

    /**
     * Fails for a connection that cannot be loaded into, whatever it contains.
     *
     * @throws LoadFailed
     */
    public function check(Connection $connection): void
    {
        $this->checkSqlMode($connection);
        $this->checkCurrentSchema($connection);
    }

    public function load(Connection $connection, PhemaSchema $schema): void
    {
        $container = Container::getInstance();

        /** @var array{concrete: Closure|string, shared: bool}|null $previousBinding */
        $previousBinding = $container->getBindings()[Blueprint::class] ?? null;
        $container->bind(Blueprint::class, LoadBlueprint::class);
        $outerDeferred = LoadBlueprint::suspendDeferred();
        $name = $connection->getNameWithReadWriteType();

        try {
            $this->migrator->usingConnection($name, function () use ($name, $schema): void {
                $connection = $this->migrator->resolveConnection($name ?? '');
                $this->check($connection);

                $load = function () use ($connection, $schema): void {
                    $schema->definition();
                    LoadBlueprint::buildDeferred();
                    $this->recordMigrations($connection, $schema);
                };

                if (in_array($connection->getDriverName(), ['pgsql', 'sqlite', 'sqlsrv'], true)) {
                    $connection->transaction(function () use ($connection, $load): void {
                        // Laravel only doubles the quotes in a string. With this setting off, a backslash
                        // would change the value, or end the string and have the rest run as SQL.
                        if ($connection->getDriverName() === 'pgsql') {
                            $connection->statement('set local standard_conforming_strings = on');
                        }

                        $load();
                    });
                } else {
                    MySqlTransport::utf8mb4($connection, fn () => $this->withExplicitTimestamps($connection, $load));
                }
            });
        } finally {
            LoadBlueprint::restoreDeferred($outerDeferred);

            if ($previousBinding === null) {
                $container->offsetUnset(Blueprint::class);
            } else {
                $container->bind(Blueprint::class, $previousBinding['concrete'], $previousBinding['shared']);
            }
        }
    }

    /**
     * With this setting off, MariaDB's default before 10.10, a "not null"
     * timestamp without a default gets one, and ON UPDATE with it.
     */
    private function withExplicitTimestamps(Connection $connection, Closure $load): void
    {
        if (! in_array($connection->scalar('select @@session.explicit_defaults_for_timestamp', [], false), [0, '0'], true)) {
            $load();

            return;
        }

        $connection->statement('set session explicit_defaults_for_timestamp = 1');

        try {
            $load();
        } finally {
            $connection->statement('set session explicit_defaults_for_timestamp = 0');
        }
    }

    private function recordMigrations(Connection $connection, PhemaSchema $schema): void
    {
        $repository = $this->migrator->getRepository();

        if (! $repository->repositoryExists()) {
            $repository->createRepository();
        }

        try {
            $connection->transaction(function () use ($repository, $schema): void {
                $recorded = array_fill_keys($repository->getRan(), true);
                $batch = $repository->getNextBatchNumber();

                foreach ($schema->migrations() as $migration) {
                    if (isset($recorded[$migration])) {
                        continue;
                    }

                    $repository->log($migration, $batch++);
                    $recorded[$migration] = true;
                }
            });
        } catch (Throwable $exception) {
            throw LoadFailed::forMigrations($connection->getDriverName(), $exception);
        }
    }

    private function checkSqlMode(Connection $connection): void
    {
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $mode = $connection->scalar('select @@session.sql_mode', [], false);

        if (is_string($mode) && in_array('NO_BACKSLASH_ESCAPES', explode(',', $mode), true)) {
            throw LoadFailed::noBackslashEscapes();
        }
    }

    private function checkCurrentSchema(Connection $connection): void
    {
        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        if (! is_string($connection->scalar('select current_schema()', [], false))) {
            throw LoadFailed::currentSchema();
        }
    }
}
