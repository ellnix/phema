<?php

declare(strict_types=1);

namespace Phema\Console;

use Illuminate\Database\Connection;
use PDO;
use Phema\SessionSettings;
use Throwable;

/**
 * SQL Server can undo a wipe, so there it shares a transaction with the load,
 * on the one connection: another would wait for ever for the locks. Laravel's
 * wipe is no use for that. It disconnects, fails half way on temporal tables
 * and on names with "]", and always on a database that tells case apart.
 */
final class SqlServerWipe
{
    /** @var list<string> The tables and views there were, by id and name. */
    private array $before = [];

    private bool $committed = false;

    public function __construct(private readonly Connection $connection) {}

    /**
     * Why the tables could not be dropped and loaded again, knowable before
     * anything is done.
     */
    public function refusal(): ?string
    {
        // Laravel's migrator reads no recorded migration then, and it runs after the commit.
        if ($this->connection->getPdo()->getAttribute(PDO::ATTR_CASE) === PDO::CASE_UPPER) {
            return "The [{$this->connection->getName()}] connection has PDO::ATTR_CASE set to PDO::CASE_UPPER, with which "
                ."Laravel's migrator cannot read its own migrations table. Remove it from the connection's options.";
        }

        // It would commit the wipe half done.
        if ($this->connection->transactionLevel() > 0) {
            return "A transaction is open on the [{$this->connection->getName()}] connection.";
        }

        $memory = $this->names('select quotename(schema_name(schema_id)) + \'.\' + quotename(name) as item from sys.tables where is_memory_optimized = 1');

        if ($memory !== []) {
            return 'SQL Server cannot drop the memory-optimised tables ['.implode(', ', $memory).'] in a transaction. Drop them first.';
        }

        return null;
    }

    /**
     * @return list<string> The tables that SQL Server keeps under another name when they are dropped.
     */
    public function ledgerTables(): array
    {
        return $this->hasLedger()
            ? $this->names('select schema_name(schema_id) + \'.\' + name as item from sys.tables where ledger_type in (2, 3) and is_dropped_ledger_table = 0')
            : [];
    }

    /**
     * @return list<string> What is left of dropped ledger tables, which nobody can drop.
     */
    public function keptForLedger(): array
    {
        if (! $this->hasLedger()) {
            return [];
        }

        // A history table goes, or is renamed, with its ledger table.
        return $this->names(
            'select schema_name(schema_id) + \'.\' + name as item from sys.tables where is_dropped_ledger_table = 1 or ledger_type = 1 '
            .'union all select schema_name(schema_id) + \'.\' + name from sys.views where is_dropped_ledger_view = 1'
        );
    }

    public function begin(): void
    {
        $this->before = $this->objects();
        $this->committed = false;
        $this->connection->beginTransaction();
    }

    /**
     * Drops every table in every schema, and the views if asked to.
     */
    public function drop(bool $views): void
    {
        SessionSettings::loading($this->connection, function () use ($views): void {
            if ($views) {
                $this->dropViews();
            }

            $this->dropEach(
                'select \'alter table \' + quotename(object_schema_name(parent_object_id)) + \'.\' + quotename(object_name(parent_object_id)) '
                .'+ \' drop constraint \' + quotename(name) as item from sys.foreign_keys where is_ms_shipped = 0'
            );

            $ledger = $this->hasLedger();

            // A temporal table goes only once its history is a table of its own.
            $this->dropEach(
                'select \'alter table \' + quotename(schema_name(schema_id)) + \'.\' + quotename(name) + \' set (system_versioning = off)\' as item '
                .'from sys.tables where temporal_type = 2'.($ledger ? ' and ledger_type = 0' : '')
            );

            $this->dropEach(
                'select \'drop table \' + quotename(schema_name(schema_id)) + \'.\' + quotename(name) as item from sys.tables where is_ms_shipped = 0'
                .($ledger ? ' and is_dropped_ledger_table = 0 and ledger_type <> 1' : '')
            );
        });
    }

    public function commit(): void
    {
        $this->connection->commit();
        $this->committed = true;
    }

    public function rollBack(): void
    {
        if (! $this->committed && $this->connection->transactionLevel() > 0) {
            $this->connection->rollBack(0);
        }
    }

    /**
     * What a failed run has cost, as the database shows it rather than as the
     * transaction should have left it. Null when the wipe was committed.
     *
     * @return ?array{bool, list<string>} Whether all that was there still is, and what has been added.
     */
    public function undone(): ?array
    {
        if ($this->committed) {
            return null;
        }

        try {
            $now = $this->objects();
        } catch (Throwable) {
            return null;
        }

        return [
            array_diff($this->before, $now) === [],
            array_values(array_map(
                static fn (string $object): string => substr($object, strpos($object, ':') + 1),
                array_diff($now, $this->before),
            )),
        ];
    }

    private function dropViews(): void
    {
        // The view of a ledger table goes with it, and not before.
        $kept = $this->hasLedger() ? ' and v.is_dropped_ledger_view = 0 and v.ledger_view_type = 0' : '';

        // A view bound to another goes first.
        do {
            $dropped = $this->dropEach(
                'select \'drop view \' + quotename(schema_name(v.schema_id)) + \'.\' + quotename(v.name) as item from sys.views as v '
                .'where v.is_ms_shipped = 0'.$kept.' and not exists (select 1 from sys.sql_expression_dependencies as d '
                .'join sys.views as o on o.object_id = d.referencing_id '
                .'where d.referenced_id = v.object_id and d.referencing_id <> v.object_id and d.is_schema_bound_reference = 1)'
            );
        } while ($dropped > 0);
    }

    /**
     * @param  literal-string  $statements  Selects the statements to run, with their names quoted by the server.
     */
    private function dropEach(string $statements): int
    {
        $found = $this->names($statements);

        foreach ($found as $statement) {
            /** @var literal-string $statement */
            $this->connection->unprepared($statement);
        }

        return count($found);
    }

    /**
     * @return list<string>
     */
    private function objects(): array
    {
        return $this->names("select concat(object_id, ':', name) as item from sys.objects where type in ('U', 'V') and is_ms_shipped = 0");
    }

    /**
     * Ledger columns are there from SQL Server 2022 on.
     */
    private function hasLedger(): bool
    {
        return $this->names("select 'yes' as item where col_length('sys.tables', 'ledger_type') is not null") !== [];
    }

    /**
     * @param  literal-string  $query  Selects one column, "item".
     * @return list<string>
     */
    private function names(string $query): array
    {
        return SessionSettings::fetching($this->connection, fn (): array => array_values(array_filter(
            array_map(static fn (mixed $row): mixed => array_values((array) $row)[0] ?? null, $this->connection->selectFromWriteConnection($query)),
            is_string(...),
        )));
    }
}
