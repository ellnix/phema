<?php

declare(strict_types=1);

namespace Phema\Load;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use LogicException;

/**
 * A key written into a create statement while foreign_key_checks is off is
 * hardly looked at, and MariaDB does not look at all of a key that waits for the
 * table such a statement makes. This accepts them only where the catalog shows
 * that the server would have added them to the finished tables.
 */
final readonly class MySqlKeyCheck
{
    /**
     * @param  list<PendingKey>  $keys  Every foreign key of the load on this connection.
     * @param  list<string>  $tables  Those the load created there.
     */
    public function __construct(
        private Connection $connection,
        private array $keys,
        private array $tables,
    ) {}

    /**
     * A key that lists no index of its target is added once more with the checks
     * on, and the server's answer stands: MySQL 8.0 names no index for a key on
     * one that is not unique, although it takes it.
     *
     * @return list<string> Why each broken key is broken, empty when none is.
     */
    public function failures(): array
    {
        // A caller who has the checks off does not get keys verified, as ever.
        if (in_array($this->connection->scalar('select @@session.foreign_key_checks', [], false), [0, '0'], true)) {
            return [];
        }

        $maria = $this->connection instanceof MySqlConnection && $this->connection->isMaria();

        // MySQL checks the keys that wait for a table itself, whatever the setting.
        if (! $maria && ! in_array(true, array_column($this->keys, 'inline'), true)) {
            return [];
        }

        ['unanswered' => $unanswered, 'other' => $failures] = $this->broken();

        foreach ($unanswered as $key) {
            try {
                $this->addAgain($key);
            } catch (LoadFailed $exception) {
                $failures["{$key->table}.{$key->name()}"] = $exception->getPrevious()?->getMessage() ?? $exception->reason;
            }
        }

        return array_map(
            fn (string $key, string $reason): string => "[{$key}]: {$reason}",
            array_keys($failures),
            array_values($failures),
        );
    }

    /**
     * @return array{unanswered: list<PendingKey>, other: array<string, string>}
     */
    private function broken(): array
    {
        $database = $this->connection->getDatabaseName();
        $prefix = $this->connection->getTablePrefix();
        $maria = $this->connection instanceof MySqlConnection && $this->connection->isMaria();
        // Once names are folded, the server's spelling of one need not be the file's.
        $folded = ! in_array($this->connection->scalar('select @@lower_case_table_names', [], false), [0, '0'], true);
        $fold = fn (string $name): string => $folded ? mb_strtolower($name) : $name;
        $listed = [];

        foreach ($this->listed($database) as $id => $key) {
            $listed[$fold($id)] = $key;
        }

        $pointing = [];

        foreach ($this->pointingInto($database) as $id => $target) {
            $pointing[$fold($id)] = $fold($target);
        }

        $nullable = [];

        foreach ($maria ? $this->cascadingFromNotNullToNullable($database, $fold) : [] as $id) {
            $nullable[$fold($id)] = true;
        }

        $innodb = [];

        foreach ($this->rows('select table_name as t from information_schema.tables where table_schema = ? and engine = ?', [$database, 'InnoDB']) as $row) {
            $innodb[$fold((string) $row['t'])] = true;
        }

        $unanswered = [];
        $other = [];
        $mine = [];
        $made = [];

        foreach ($this->tables as $table) {
            $made[$fold($prefix.$table)] = true;
        }

        foreach ($this->keys as $key) {
            $table = $fold($prefix.$key->table);
            $id = $fold("{$database}.{$prefix}{$key->table}.{$key->name()}");
            $mine[$id] = true;

            // Other engines take a foreign key and keep none, however it is added.
            if (! $key->inline || ! isset($innodb[$table])) {
                continue;
            }

            if (! isset($listed[$id])) {
                $unanswered[] = $key;
            } elseif (isset($nullable[$id])) {
                $other["{$key->table}.{$key->name()}"] = 'it cascades updates from a column that may be null into one that may not';
            }
        }

        // Keys of tables that were there before.
        foreach ($maria ? $pointing : [] as $id => $target) {
            if (isset($mine[$id]) || ! isset($made[$target], $innodb[$target])) {
                continue;
            }

            if (! isset($listed[$id])) {
                $other[$id] = 'it was there before, and no index of its new target answers it';
            } elseif (isset($nullable[$id])) {
                $other[$id] = 'it was there before, and cascades updates into its new target from a column that may be null';
            }
        }

        return ['unanswered' => $unanswered, 'other' => $other];
    }

    /**
     * The index each foreign key uses; a key for which the server found none is
     * left out.
     *
     * @return array<string, string> By "database.table.name".
     */
    private function listed(string $database): array
    {
        $keys = [];
        $rows = $this->rows(
            'select constraint_schema as s, table_name as t, constraint_name as n, unique_constraint_name as u '
            .'from information_schema.referential_constraints where constraint_schema = ? or unique_constraint_schema = ?',
            [$database, $database],
        );

        foreach ($rows as $row) {
            if ($row['u'] !== null) {
                $keys["{$row['s']}.{$row['t']}.{$row['n']}"] = $row['u'];
            }
        }

        return $keys;
    }

    /**
     * Every foreign key that points into this database, with its target.
     *
     * @return array<string, string> By "database.table.name".
     */
    private function pointingInto(string $database): array
    {
        $keys = [];
        $rows = $this->rows(
            'select table_schema as s, table_name as t, constraint_name as n, referenced_table_name as target '
            .'from information_schema.key_column_usage where referenced_table_schema = ?',
            [$database],
        );

        foreach ($rows as $row) {
            $keys["{$row['s']}.{$row['t']}.{$row['n']}"] = (string) $row['target'];
        }

        return $keys;
    }

    /**
     * MariaDB refuses to add a key that updates a column that may not be null
     * from one that may, but takes it in a create statement with the checks off
     * and lists it like any other. MySQL adds it either way.
     *
     * @param  Closure(string): string  $fold
     * @return list<string> Those keys into this database, as "database.table.name".
     */
    private function cascadingFromNotNullToNullable(string $database, Closure $fold): array
    {
        $rows = $this->rows(
            'select k.table_schema as s, k.table_name as t, k.constraint_name as n, k.column_name as c, '
            .'k.referenced_table_name as rt, k.referenced_column_name as rc from information_schema.key_column_usage k '
            .'join information_schema.referential_constraints r on r.constraint_schema = k.constraint_schema '
            .'and r.table_name = k.table_name and r.constraint_name = k.constraint_name '
            .'where k.referenced_table_schema = ? and r.update_rule = ?',
            [$database, 'CASCADE'],
        );

        if ($rows === []) {
            return [];
        }

        // Read apart from the keys: a join would open every table of the server.
        $schemas = array_values(array_unique([$database, ...array_map(fn (array $row): string => (string) $row['s'], $rows)]));
        $places = implode(', ', array_fill(0, count($schemas), '?'));
        $nullable = [];

        // Column names are compared without case on every server.
        $at = fn (?string $schema, ?string $table, ?string $column): string => $fold("{$schema}.{$table}.").mb_strtolower((string) $column);

        foreach ($this->rows("select table_schema as s, table_name as t, column_name as c, is_nullable as n from information_schema.columns where table_schema in ({$places})", $schemas) as $column) {
            $nullable[$at($column['s'], $column['t'], $column['c'])] = $column['n'] === 'YES';
        }

        $keys = [];

        foreach ($rows as $row) {
            if (! ($nullable[$at($row['s'], $row['t'], $row['c'])] ?? true) && ($nullable[$at($database, $row['rt'], $row['rc'])] ?? false)) {
                $keys[] = "{$row['s']}.{$row['t']}.{$row['n']}";
            }
        }

        return $keys;
    }

    private function addAgain(PendingKey $key): void
    {
        LoadBlueprint::dropForeignKey($key);
        LoadBlueprint::addForeignKey($key);
    }

    /**
     * @param  list<string>  $bindings
     * @return list<array<string, ?string>>
     */
    private function rows(string $sql, array $bindings): array
    {
        $rows = [];

        foreach ($this->connection->selectFromWriteConnection($sql, $bindings) as $row) {
            $values = [];

            foreach ((array) $row as $name => $value) {
                $values[strtolower((string) $name)] = $value === null || is_string($value) ? $value : throw new LogicException("The catalog value [{$name}] is not a string.");
            }

            $rows[] = $values;
        }

        return $rows;
    }
}
