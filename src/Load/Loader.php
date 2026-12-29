<?php

declare(strict_types=1);

namespace Phema\Load;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Blueprint;
use Phema\PhemaSchema;

final readonly class Loader
{
    public function __construct(
        private Migrator $migrator,
    ) {}

    public function load(Connection $connection, PhemaSchema $schema): void
    {
        $this->checkSqlMode($connection);

        $container = Container::getInstance();
        $previousBinding = $this->blueprintBinding($container);
        $previousInstance = $container->resolved(Blueprint::class) && $container->isShared(Blueprint::class)
            ? $container->make(Blueprint::class)
            : null;

        $container->bind(Blueprint::class, LoadBlueprint::class);
        LoadBlueprint::clearDeferred($connection);

        try {
            $this->migrator->usingConnection($connection->getName(), function () use ($connection, $schema): void {
                $load = function () use ($connection, $schema): void {
                    $schema->definition();
                    LoadBlueprint::buildDeferred($connection);
                    $this->recordMigrations($schema);
                };

                if (in_array($connection->getDriverName(), ['pgsql', 'sqlite', 'sqlsrv'], true)) {
                    $connection->transaction($load);
                } else {
                    $load();
                }
            });
        } finally {
            LoadBlueprint::clearDeferred($connection);

            if ($previousBinding === null) {
                $container->offsetUnset(Blueprint::class);
            } else {
                $container->bind(Blueprint::class, $previousBinding['concrete'], $previousBinding['shared']);
            }

            if ($previousInstance !== null) {
                $container->instance(Blueprint::class, $previousInstance);
            }
        }
    }

    /**
     * @return array{concrete: Closure|string, shared: bool}|null
     */
    private function blueprintBinding(Container $container): ?array
    {
        $binding = $container->getBindings()[Blueprint::class] ?? null;

        if ($binding === null) {
            return null;
        }

        if (! is_array($binding)
            || ! isset($binding['concrete'], $binding['shared'])
            || (! $binding['concrete'] instanceof Closure && ! is_string($binding['concrete']))
            || ! is_bool($binding['shared'])) {
            throw new LoadFailed('Laravel returned an invalid Blueprint container binding.');
        }

        return $binding;
    }

    private function recordMigrations(PhemaSchema $schema): void
    {
        $repository = $this->migrator->getRepository();

        if (! $repository->repositoryExists()) {
            $repository->createRepository();
        }

        $recorded = array_fill_keys($repository->getRan(), true);
        $batch = $repository->getNextBatchNumber();

        foreach ($schema->migrations() as $migration) {
            if (isset($recorded[$migration])) {
                continue;
            }

            $repository->log($migration, $batch++);
            $recorded[$migration] = true;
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
}
