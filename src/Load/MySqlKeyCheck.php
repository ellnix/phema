<?php

declare(strict_types=1);

namespace Phema\Load;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use LogicException;
use Throwable;

/**
 * A key written into a create statement while foreign_key_checks is off is
 * hardly looked at. This accepts it only where the catalog shows that the
 * server would have added it to the finished tables.
 */
final readonly class MySqlKeyCheck
{
    public function __construct(
        private Connection $connection,
        private PendingKeys $pending,
    ) {}

    /**
     * Keys that no index of their target answers are added once more, with the
     * checks on, so that the server itself decides about them.
     *
     * @return list<string> Why each broken key is broken, empty when none is.
     */
    public function failures(): array
    {
        $unanswered = $this->broken()['unanswered'];
        $refused = [];

        foreach ($unanswered as $key) {
            try {
                $this->addAgain($key);
            } catch (Throwable $exception) {
                $refused["{$key->table}.{$key->name()}"] = $exception->getMessage();
            }
        }

        $rest = $this->broken();

        foreach ($rest['unanswered'] as $key) {
            $refused["{$key->table}.{$key->name()}"] ??= 'no index of the referenced table answers it';
        }

        $failures = [];

        foreach ([...$refused, ...$rest['other']] as $key => $reason) {
            $failures[] = "[{$key}]: {$reason}";
        }

        return $failures;
    }

    /**
     * @return array{unanswered: list<PendingKey>, other: array<string, string>}
     */
    private function broken(): array
    {
        $database = $this->connection->getDatabaseName();
        $prefix = $this->connection->getTablePrefix();
        $maria = $this->connection->getDriverName() === 'mariadb' || $this->isMaria();
        $listed = $this->listed($database);
        $pointing = $this->pointingInto($database);
        $innodb = [];

        foreach ($this->rows('select table_name as t from information_schema.tables where table_schema = ? and engine = ?', [$database, 'InnoDB']) as $row) {
            $innodb[$row['t']] = true;
        }

        $indexes = [];

        foreach ($this->pending->indexes as $table => $declared) {
            $indexes[$prefix.$table] = $declared;
        }

        $unanswered = [];
        $other = [];
        $mine = [];
        // The indexes that keys add, by the time each key's turn comes: a key is named like its index.
        $made = [];

        foreach ($this->pending->keys as $key) {
            $table = $prefix.$key->table;
            $id = "{$database}.{$table}.{$key->name()}";
            $mine[$id] = true;

            // Other engines take a foreign key and keep none, however it is added.
            if ($key->inline && isset($innodb[$table])) {
                [$index, $onUpdate] = $listed[$id] ?? [null, null];
                [$target, $nullable] = $pointing[$id] ?? [null, false];

                if ($index === null) {
                    $unanswered[] = $key;
                } elseif (isset($indexes[$target]) && ! isset($indexes[$target][$index]) && ! isset($made[$target][$index])) {
                    $other["{$key->table}.{$key->name()}"] = "it uses the index [{$index}], which only a later key makes";
                } elseif ($maria && $onUpdate === 'CASCADE' && $nullable) {
                    $other["{$key->table}.{$key->name()}"] = 'it cascades updates from a column that may be null into one that may not';
                }
            }

            $made[$table][$key->name()] = true;
        }

        // Keys of tables that were there before, which the server checks when it creates their target.
        foreach ($pointing as $id => [$target, $nullable]) {
            if (isset($mine[$id]) || ! isset($indexes[$target], $innodb[$target])) {
                continue;
            }

            [$index, $onUpdate] = $listed[$id] ?? [null, null];

            if ($index === null) {
                $other[$id] = 'it was there before, and no index of its new target answers it';
            } elseif ($maria && $onUpdate === 'CASCADE' && $nullable) {
                $other[$id] = 'it was there before, and cascades updates into its new target from a column that may be null';
            }
        }

        return ['unanswered' => $unanswered, 'other' => $other];
    }

    /**
     * The index each foreign key uses, null where the server found none, and
     * what it does on update.
     *
     * @return array<string, array{?string, string}> By "database.table.name".
     */
    private function listed(string $database): array
    {
        $keys = [];
        $rows = $this->rows(
            'select constraint_schema as s, table_name as t, constraint_name as n, unique_constraint_name as u, update_rule as r '
            .'from information_schema.referential_constraints where constraint_schema = ? or unique_constraint_schema = ?',
            [$database, $database],
        );

        foreach ($rows as $row) {
            $keys["{$row['s']}.{$row['t']}.{$row['n']}"] = [$row['u'], (string) $row['r']];
        }

        return $keys;
    }

    /**
     * Every foreign key that points into this database, with its target and
     * whether it brings NULL from a column that may hold it into one that may
     * not be followed.
     *
     * @return array<string, array{string, bool}> By "database.table.name".
     */
    private function pointingInto(string $database): array
    {
        $keys = [];
        $rows = $this->rows(
            'select k.table_schema as s, k.table_name as t, k.constraint_name as n, k.referenced_table_name as target, '
            .'c.is_nullable as from_null, r.is_nullable as into_null from information_schema.key_column_usage k '
            .'left join information_schema.columns c on c.table_schema = k.table_schema and c.table_name = k.table_name '
            .'and c.column_name = k.column_name left join information_schema.columns r on r.table_schema = k.referenced_table_schema '
            .'and r.table_name = k.referenced_table_name and r.column_name = k.referenced_column_name '
            .'where k.referenced_table_schema = ?',
            [$database],
        );

        foreach ($rows as $row) {
            $id = "{$row['s']}.{$row['t']}.{$row['n']}";
            $keys[$id] = [(string) $row['target'], ($keys[$id][1] ?? false) || ($row['from_null'] === 'NO' && $row['into_null'] === 'YES')];
        }

        return $keys;
    }

    private function addAgain(PendingKey $key): void
    {
        $blueprint = new LoadBlueprint($this->connection, $key->table);
        $blueprint->dropForeign($key->name());
        $blueprint->build();

        $blueprint = new LoadBlueprint($this->connection, $key->table);
        $blueprint->add($key->definition);
        $blueprint->build();
    }

    private function isMaria(): bool
    {
        $row = $this->rows('select version() as v', [])[0] ?? [];

        return str_contains((string) ($row['v'] ?? ''), 'MariaDB');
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
