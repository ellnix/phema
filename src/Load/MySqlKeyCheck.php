<?php

declare(strict_types=1);

namespace Phema\Load;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use LogicException;

/**
 * A key written into a create statement while foreign_key_checks is off is
 * hardly looked at. This accepts one only where the catalog shows that the
 * server would have added it, and otherwise has the server add it again.
 *
 * Tables are looked for in the session's current database, where unqualified
 * statements make them, whatever the config names.
 */
final readonly class MySqlKeyCheck
{
    /**
     * @param  list<PendingKey>  $keys  Those a create statement made on this connection.
     */
    public function __construct(
        private Connection $connection,
        private array $keys,
    ) {}

    /**
     * @return list<string> The names of the tables that foreign keys point into, folded.
     */
    public static function targets(Connection $connection): array
    {
        $fold = self::folder($connection);

        return array_map(
            fn (array $row): string => $fold((string) $row['t']),
            self::rows($connection, 'select referenced_table_name as t from information_schema.key_column_usage where referenced_table_schema = database()'),
        );
    }

    /**
     * How a name the server gives compares with one from the file: once names
     * are folded, they need not be spelt alike.
     *
     * @return Closure(string): string
     */
    public static function folder(Connection $connection): Closure
    {
        return in_array($connection->scalar('select @@lower_case_table_names', [], false), [0, '0'], true)
            ? fn (string $name): string => $name
            : self::lowerer($connection);
    }

    /**
     * Lower case as the server has it, which PHP's is not for every letter.
     * Column names are compared this way on every server, table names only where
     * the server folds them.
     *
     * @return Closure(string): string
     */
    private static function lowerer(Connection $connection): Closure
    {
        $known = [];

        return function (string $name) use ($connection, &$known): string {
            // Both agree on ASCII, which needs no query.
            if (preg_match('/[^\x00-\x7F]/', $name) !== 1) {
                return strtolower($name);
            }

            return $known[$name] ??= (string) self::rows($connection, 'select lower(convert(? using utf8mb3) collate utf8mb3_general_ci) as l', [$name])[0]['l'];
        };
    }

    public static function keeps(PendingKey $key): bool
    {
        return self::rows(
            $key->connection,
            'select constraint_name as n from information_schema.referential_constraints '
            .'where constraint_schema = database() and table_name = ? and constraint_name = ?',
            [$key->connection->getTablePrefix().$key->table, $key->name()],
        ) !== [];
    }

    /**
     * A key is added once more with the checks on, and the server's answer
     * stands, where it lists no index of its target, where MariaDB may refuse it
     * for what it cascades into (which depends on the version and the sql_mode),
     * and where it spells a name of its target otherwise: the server takes the
     * target's spelling only from a table that exists.
     *
     * @return list<string> Why each broken key is broken, empty when none is.
     */
    public function failures(): array
    {
        ['doubtful' => $doubtful, 'missing' => $failures] = $this->sorted();

        foreach ($doubtful as $key) {
            try {
                LoadBlueprint::dropForeignKey($key);
                LoadBlueprint::addForeignKey($key);
            } catch (LoadFailed $exception) {
                $failures[] = "[{$key->table}.{$key->name()}]: ".($exception->getPrevious()?->getMessage() ?? $exception->reason);
            }
        }

        return $failures;
    }

    /**
     * @return array{doubtful: list<PendingKey>, missing: list<string>}
     */
    private function sorted(): array
    {
        $prefix = $this->connection->getTablePrefix();
        $fold = self::folder($this->connection);
        $listed = [];

        $cascades = [];

        foreach (self::rows($this->connection, 'select table_name as t, constraint_name as n, unique_constraint_name as u, update_rule as r from information_schema.referential_constraints where constraint_schema = database()') as $row) {
            // Empty where PDO is told to fetch NULL as a string.
            $listed[$fold("{$row['t']}.{$row['n']}")] = ($row['u'] ?? '') !== '';

            if ($row['r'] === 'CASCADE') {
                $cascades[$fold("{$row['t']}.{$row['n']}")] = true;
            }
        }

        $engines = [];

        foreach (self::rows($this->connection, 'select table_name as t, engine as e from information_schema.tables where table_schema = database()') as $row) {
            $engines[$fold((string) $row['t'])] = strtolower((string) $row['e']);
        }

        $unlike = $this->unlikeTheirColumns($fold, $cascades);

        $doubtful = [];
        $missing = [];

        foreach ($this->keys as $key) {
            $id = $fold("{$prefix}{$key->table}.{$key->name()}");

            if (! isset($listed[$id])) {
                // Other engines take a foreign key and keep none, however it is added.
                if (in_array($engines[$fold($prefix.$key->table)] ?? 'innodb', ['', 'innodb'], true)) {
                    $missing[] = "[{$key->table}.{$key->name()}]: the server lists no such key";
                }
            } elseif (! $listed[$id] || isset($unlike[$id])) {
                $doubtful[] = $key;
            }
        }

        return ['doubtful' => $doubtful, 'missing' => $missing];
    }

    /**
     * The keys that do not agree with the columns they end at: a name spelt
     * otherwise, or, on MariaDB, an update that cascades from a column that may
     * not be null into one that may. It takes such a key in a create statement
     * with the checks off and lists it like any other. MySQL adds it either way.
     *
     * @param  Closure(string): string  $fold
     * @param  array<string, true>  $cascades  Those that cascade updates.
     * @return array<string, true> By "table.name", in the current database.
     */
    private function unlikeTheirColumns(Closure $fold, array $cascades): array
    {
        $lower = self::lowerer($this->connection);
        $at = fn (?string $table, ?string $column): string => $fold((string) $table).'.'.$lower((string) $column);
        $columns = [];

        foreach (self::rows($this->connection, 'select table_name as t, column_name as c, is_nullable as n from information_schema.columns where table_schema = database()') as $column) {
            $columns[$at($column['t'], $column['c'])] = $column;
        }

        $maria = $this->connection instanceof MySqlConnection && $this->connection->isMaria();
        $unlike = [];
        $rows = self::rows(
            $this->connection,
            'select table_name as t, constraint_name as n, column_name as c, referenced_table_name as rt, referenced_column_name as rc '
            .'from information_schema.key_column_usage where table_schema = database() and referenced_table_schema = database()',
        );

        foreach ($rows as $row) {
            $id = $fold("{$row['t']}.{$row['n']}");
            $from = $columns[$at($row['t'], $row['c'])] ?? null;
            $into = $columns[$at($row['rt'], $row['rc'])] ?? null;

            if ($into === null) {
                continue;
            }

            if ($into['t'] !== $row['rt'] || $into['c'] !== $row['rc']
                || ($maria && isset($cascades[$id]) && ($from['n'] ?? null) === 'NO' && $into['n'] === 'YES')) {
                $unlike[$id] = true;
            }
        }

        return $unlike;
    }

    /**
     * @param  list<string>  $bindings
     * @return list<array<string, ?string>>
     */
    private static function rows(Connection $connection, string $sql, array $bindings = []): array
    {
        $rows = [];

        foreach ($connection->selectFromWriteConnection($sql, $bindings) as $row) {
            $values = [];

            foreach ((array) $row as $name => $value) {
                $values[strtolower((string) $name)] = $value === null || is_string($value) ? $value : throw new LogicException("The catalog value [{$name}] is not a string.");
            }

            $rows[] = $values;
        }

        return $rows;
    }
}
