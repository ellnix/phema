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
            // One letter for one letter, as the server does it: "İ" gives "i".
            : fn (string $name): string => mb_convert_case($name, MB_CASE_LOWER_SIMPLE, 'UTF-8');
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
     * A key that lists no index of its target, or that MariaDB may refuse for
     * what it cascades into, is added once more with the checks on, and the
     * server's answer stands: it depends on the version and the sql_mode.
     *
     * @return list<string> Why each broken key is broken, empty when none is.
     */
    public function failures(): array
    {
        // A caller who has the checks off does not get keys verified, as ever.
        if (in_array($this->connection->scalar('select @@session.foreign_key_checks', [], false), [0, '0'], true)) {
            return [];
        }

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

        foreach (self::rows($this->connection, 'select table_name as t, constraint_name as n, unique_constraint_name as u from information_schema.referential_constraints where constraint_schema = database()') as $row) {
            // Empty where PDO is told to fetch NULL as a string.
            $listed[$fold("{$row['t']}.{$row['n']}")] = ($row['u'] ?? '') !== '';
        }

        $engines = [];

        foreach (self::rows($this->connection, 'select table_name as t, engine as e from information_schema.tables where table_schema = database()') as $row) {
            $engines[$fold((string) $row['t'])] = strtolower((string) $row['e']);
        }

        $maria = $this->connection instanceof MySqlConnection && $this->connection->isMaria();
        $cascading = [];

        foreach ($maria ? $this->cascadingFromNotNullToNullable($fold) : [] as $id) {
            $cascading[$id] = true;
        }

        $doubtful = [];
        $missing = [];

        foreach ($this->keys as $key) {
            $id = $fold("{$prefix}{$key->table}.{$key->name()}");

            if (! isset($listed[$id])) {
                // Other engines take a foreign key and keep none, however it is added.
                if (in_array($engines[$fold($prefix.$key->table)] ?? 'innodb', ['', 'innodb'], true)) {
                    $missing[] = "[{$key->table}.{$key->name()}]: the server lists no such key";
                }
            } elseif (! $listed[$id] || isset($cascading[$id])) {
                $doubtful[] = $key;
            }
        }

        return ['doubtful' => $doubtful, 'missing' => $missing];
    }

    /**
     * MariaDB may refuse a key that updates a column that may not be null from
     * one that may, but takes it in a create statement with the checks off and
     * lists it like any other. MySQL adds it either way.
     *
     * @param  Closure(string): string  $fold
     * @return list<string> Those of the current database, as "table.name".
     */
    private function cascadingFromNotNullToNullable(Closure $fold): array
    {
        $rows = self::rows(
            $this->connection,
            'select k.table_name as t, k.constraint_name as n, k.column_name as c, '
            .'k.referenced_table_name as rt, k.referenced_column_name as rc from information_schema.key_column_usage k '
            .'join information_schema.referential_constraints r on r.constraint_schema = k.constraint_schema '
            .'and r.table_name = k.table_name and r.constraint_name = k.constraint_name '
            .'where k.table_schema = database() and r.constraint_schema = database() and r.update_rule = ?',
            ['CASCADE'],
        );

        if ($rows === []) {
            return [];
        }

        // Read apart from the keys: a join would open every table of the server.
        // Column names are compared without case on every server.
        $at = fn (?string $table, ?string $column): string => $fold((string) $table).'.'.mb_strtolower((string) $column);
        $nullable = [];

        foreach (self::rows($this->connection, 'select table_name as t, column_name as c, is_nullable as n from information_schema.columns where table_schema = database()') as $column) {
            $nullable[$at($column['t'], $column['c'])] = $column['n'] === 'YES';
        }

        $keys = [];

        foreach ($rows as $row) {
            if (! ($nullable[$at($row['t'], $row['c'])] ?? true) && ($nullable[$at($row['rt'], $row['rc'])] ?? false)) {
                $keys[] = $fold("{$row['t']}.{$row['n']}");
            }
        }

        return $keys;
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
