<?php

declare(strict_types=1);

namespace Phema\Load;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Blueprint;
use Phema\PdoParser;
use Phema\PhemaSchema;
use Phema\SessionSettings;
use Throwable;

final readonly class Loader
{
    public function __construct(
        private Migrator $migrator,
        private DatabaseManager $databases,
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

        if (PdoParser::misreadsPrefix($connection)) {
            throw LoadFailed::prefix();
        }
    }

    public function load(Connection $connection, PhemaSchema $schema): void
    {
        $this->withLoadBlueprint($connection, new PendingKeys, function (Connection $connection) use ($schema): void {
            $this->check($connection);

            $load = function () use ($connection, $schema): void {
                $schema->definition();
                LoadBlueprint::finishKeys();
                $this->recordMigrations($connection, $schema);
            };

            SessionSettings::loading($connection, function () use ($connection, $load): void {
                if (in_array($connection->getDriverName(), ['pgsql', 'sqlite', 'sqlsrv'], true)) {
                    $connection->transaction($load);
                } else {
                    $this->withExplicitTimestamps($connection, $load);
                }
            });
        });
    }

    /**
     * Compiles and checks what load() would send, without sending it. Every
     * connection only pretends, so that a query the file makes itself changes
     * nothing. It gets an empty answer too, and what fails after one might well
     * succeed in a load.
     *
     * @return ?string Why the file could not be checked to its end, if so.
     *
     * @throws LoadFailed When a load would fail.
     */
    public function dryRun(Connection $connection, PhemaSchema $schema): ?string
    {
        $failure = null;
        $asked = false;

        $this->withLoadBlueprint($connection, new PendingKeys(dryRun: true), function (Connection $connection) use ($schema, &$failure, &$asked): void {
            $connections = $this->everyConnection($connection);

            $work = function () use ($schema, $connections, &$failure, &$asked): void {
                try {
                    $schema->definition();
                    LoadBlueprint::finishKeys();
                } catch (Throwable $exception) {
                    $failure = $exception;
                    $asked = array_filter($connections, static fn (Connection $each): bool => $each->getQueryLog() !== []) !== [];
                }
            };

            array_reduce(
                $connections,
                static fn (Closure $inner, Connection $each): Closure => static fn (): array => $each->pretend($inner),
                $work,
            )();
        });

        if ($failure === null) {
            return null;
        }

        $failure = $failure instanceof LoadFailed ? $failure : LoadFailed::forDefinition($failure);

        return $asked ? $failure->reason : throw $failure;
    }

    /**
     * The one loaded into, those already open and whatever a configured name can
     * lead to. Making a connection does not yet reach its server.
     *
     * @return list<Connection>
     */
    private function everyConnection(Connection $target): array
    {
        $connections = [$target, ...array_values($this->databases->getConnections())];

        foreach (array_keys((array) config('database.connections')) as $name) {
            foreach (['', '::read', '::write', '::direct'] as $type) {
                try {
                    $connections[] = $this->databases->connection($name.$type);
                } catch (Throwable) {
                    // What cannot be made is nothing the file could query.
                }
            }
        }

        return array_values(array_combine(array_map(spl_object_id(...), $connections), $connections));
    }

    /**
     * @param  Closure(Connection): void  $work
     */
    private function withLoadBlueprint(Connection $connection, PendingKeys $pending, Closure $work): void
    {
        $container = Container::getInstance();

        /** @var array{concrete: Closure|string, shared: bool}|null $previousBinding */
        $previousBinding = $container->getBindings()[Blueprint::class] ?? null;
        $container->bind(Blueprint::class, LoadBlueprint::class);
        $outerKeys = LoadBlueprint::suspendPending($pending);
        $name = $connection->getNameWithReadWriteType();

        try {
            $this->migrator->usingConnection($name, function () use ($name, $work): void {
                $work($this->migrator->resolveConnection($name ?? ''));
            });
        } finally {
            LoadBlueprint::restorePending($outerKeys);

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
