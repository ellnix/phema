<?php

declare(strict_types=1);

namespace Phema\Load;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Blueprint;
use Phema\LaravelCleanup;
use Phema\PdoParser;
use Phema\PhemaSchema;
use Phema\SessionSettings;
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
        // Refuses here, before phema:setup:fresh drops anything, a PDO whose attributes cannot be set.
        SessionSettings::fetching($connection, function () use ($connection): void {
            $this->checkSqlMode($connection);
            $this->checkCurrentSchema($connection);
            $this->currentSqlServerSchema($connection);

            if (PdoParser::misreadsPrefix($connection)) {
                throw LoadFailed::prefix();
            }
        });
    }

    /**
     * The schema new tables go into on SQL Server, which is what schema_name()
     * says: Laravel hides some schemas from its own answer. A connection without
     * a "database" setting is refused, since the server then picks the login's
     * default, and so is a system database.
     *
     * @return ?string Null for another driver.
     *
     * @throws LoadFailed
     */
    public function currentSqlServerSchema(Connection $connection): ?string
    {
        if ($connection->getDriverName() !== 'sqlsrv') {
            return null;
        }

        if ((string) $connection->getDatabaseName() === '') {
            throw LoadFailed::unnamedDatabase((string) $connection->getName());
        }

        // The application's PDO attributes could change both the names and the nulls.
        $row = SessionSettings::fetching($connection, fn (): array => (array) $connection->selectOne(
            'select iif(db_id() <= 4, db_name(), null) as system_database, schema_name() as current_schema_name',
            [],
            false,
        ));

        if (is_string($row['system_database'] ?? null)) {
            throw LoadFailed::systemDatabase($row['system_database'], (string) $connection->getName());
        }

        $schema = $row['current_schema_name'] ?? null;

        if (! is_string($schema)) {
            throw LoadFailed::currentSchema('SQL Server', 'schema_name()');
        }

        return $schema;
    }

    public function load(Connection $connection, PhemaSchema $schema): void
    {
        $this->withLoadBlueprint($connection, new PendingKeys, function (Connection $connection) use ($schema): void {
            $this->check($connection);

            $load = function () use ($connection, $schema): void {
                $transaction = $this->sqlServerTransaction($connection);
                $schema->definition();
                LoadBlueprint::finishKeys();
                // Before the names are written too: they would reach what was there before.
                $this->checkTransaction($connection, $transaction);
                $this->recordMigrations($connection, $schema);
                $this->checkTransaction($connection, $transaction);
            };

            SessionSettings::loading($connection, function () use ($connection, $load): void {
                if (in_array($connection->getDriverName(), ['pgsql', 'sqlite', 'sqlsrv'], true)) {
                    $this->inTransaction($connection, $load);
                } else {
                    $this->withExplicitTimestamps($connection, $load);
                }
            });
        });
    }

    /**
     * Compiles and checks what load() would send, without sending it. This runs
     * definition(), so only for a file that may run twice, see SchemaShape.
     * The connection also pretends: an application may give its schema builder
     * another blueprint, which would send what it builds.
     *
     * @throws LoadFailed When a load would fail.
     */
    public function dryRun(Connection $connection, PhemaSchema $schema): void
    {
        $this->withLoadBlueprint($connection, new PendingKeys(dryRun: true), function (Connection $connection) use ($schema): void {
            try {
                LaravelCleanup::around($connection->pretend(...), function () use ($schema): void {
                    $schema->definition();
                    LoadBlueprint::finishKeys();
                });
            } catch (LoadFailed $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                throw LoadFailed::forDefinition($exception);
            }
        });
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
            LaravelCleanup::around(
                fn (Closure $callback): mixed => $this->migrator->usingConnection($name, $callback),
                function () use ($name, $work): void {
                    $work($this->migrator->resolveConnection($name ?? ''));
                },
            );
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
     * Where the server has ended the transaction itself, SQL Server's does not
     * let a savepoint be rolled back to, and that error would hide the load's.
     */
    private function inTransaction(Connection $connection, Closure $load): void
    {
        $failed = new class
        {
            public ?Throwable $load = null;
        };

        try {
            $connection->transaction(function () use ($load, $failed): void {
                try {
                    $load();
                } catch (Throwable $exception) {
                    $failed->load = $exception;

                    throw $exception;
                }
            });
        } catch (Throwable $exception) {
            throw $failed->load ?? $exception;
        }
    }

    /**
     * @return ?string Null for an engine that does not end a transaction on its own and go on.
     */
    private function sqlServerTransaction(Connection $connection): ?string
    {
        if ($connection->getDriverName() !== 'sqlsrv') {
            return null;
        }

        $id = $connection->scalar('select cast(current_transaction_id() as varchar(20))', [], false);

        return is_string($id) ? $id : '';
    }

    /**
     * SQL Server can end a transaction by itself, as XACT_ABORT or a DDL trigger
     * does. A schema file that catches the error goes on outside it, and what it
     * makes then is committed whatever happens next.
     *
     * @throws LoadFailed
     */
    private function checkTransaction(Connection $connection, ?string $transaction): void
    {
        if ($this->sqlServerTransaction($connection) !== $transaction) {
            throw LoadFailed::transactionEnded();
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
            throw LoadFailed::currentSchema('PostgreSQL', 'current_schema()');
        }
    }
}
