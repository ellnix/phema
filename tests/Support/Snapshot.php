<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The native catalog of a database, without our reader: the evidence a round
 * trip compares. Only the differences of section 2.3 may be normalised, on
 * both sides, each with a comment naming it.
 *
 * An engine adds an arm here. One that runs a program must check its exit code.
 */
final class Snapshot
{
    /**
     * @return array<array-key, mixed> Never empty, so that two failed snapshots cannot compare equal.
     */
    public static function of(TestDatabase $database): array
    {
        $connection = DB::connection($database->connection);

        $snapshot = match ($database->engine) {
            'sqlite' => self::sqlite($connection),
            default => throw new InvalidArgumentException("No snapshot for [{$database->engine}] yet."),
        };

        if ($snapshot === []) {
            throw new RuntimeException("The snapshot of [{$database->name}] is empty.");
        }

        return $snapshot;
    }

    /**
     * @return list<array<array-key, string>> A NULL is the empty string, which no default is written as.
     */
    private static function rows(Connection $connection, string $query, string ...$bindings): array
    {
        return array_values(array_map(
            fn (mixed $row): array => array_map(fn (mixed $value): string => is_scalar($value) ? (string) $value : '', (array) $row),
            $connection->select($query, $bindings),
        ));
    }

    /**
     * Pragmas, plus what only the CREATE TABLE text shows.
     *
     * @return array<string, mixed>
     */
    private static function sqlite(Connection $connection): array
    {
        $snapshot = [];

        foreach (self::rows($connection, "select type, name, sql from sqlite_master where type in ('view', 'trigger') order by name") as $object) {
            $snapshot["{$object['type']} {$object['name']}"] = $object['sql'];
        }

        // The loader records migrations in a table of its own, which is not part of the structure.
        foreach (self::rows($connection, "select name, type, wr, strict from pragma_table_list where schema = 'main' and name not like 'sqlite\_%' escape '\' and name <> 'migrations' order by name") as $table) {
            $name = $table['name'];
            $columns = self::rows($connection, 'select name, type, "notnull", dflt_value, pk, hidden from pragma_table_xinfo(?) order by cid', $name);
            $sql = $connection->scalar('select sql from sqlite_master where name = ?', [$name]);
            $sql = is_string($sql) ? $sql : '';
            $lonePrimary = count(array_filter($columns, fn (array $column): bool => $column['pk'] !== '0')) === 1;

            foreach ($columns as &$column) {
                // 2.3: a type name in another case.
                $column['type'] = strtolower($column['type']);
                $isPrimary = $column['pk'] !== '0';

                // 2.3: int, tinyint, smallint, mediumint and bigint become integer.
                if (! $isPrimary && in_array($column['type'], ['int', 'tinyint', 'smallint', 'mediumint', 'bigint'], true)) {
                    $column['type'] = 'integer';
                }

                // 2.3: INTEGER PRIMARY KEY becomes bigIncrements, which says "not null" about the rowid.
                if ($isPrimary && $lonePrimary && $column['type'] === 'integer') {
                    $column['notnull'] = '1';
                }
            }
            unset($column);

            $indexes = [];

            foreach (self::rows($connection, 'select name, "unique", origin, partial from pragma_index_list(?)', $name) as $index) {
                // The primary key is in the columns' "pk".
                if ($index['origin'] === 'pk') {
                    continue;
                }

                $parts = self::rows($connection, 'select name, "desc", coll from pragma_index_xinfo(?) where key = 1 order by seqno', $index['name']);
                // 2.3: an inline UNIQUE gets the name Laravel would give it.
                $indexName = $index['origin'] === 'u'
                    ? str_replace(['-', '.'], '_', strtolower($name.'_'.implode('_', array_column($parts, 'name')).'_unique'))
                    : $index['name'];
                $indexes[$indexName] = [$index['unique'], $index['partial'], $parts];
            }

            ksort($indexes);
            $keys = array_map(function (array $key) use ($connection): string {
                // SQLite numbers keys from the last one written.
                unset($key['id']);

                // "references x" without columns means x's primary key, which the file has to name (1.4).
                if ($key['to'] === '') {
                    $primary = self::rows($connection, 'select name from pragma_table_xinfo(?) where pk = cast(? as integer)', $key['table'], (string) ((int) $key['seq'] + 1));
                    $key['to'] = $primary[0]['name'] ?? '';
                }

                return (string) json_encode($key);
            }, self::rows($connection, 'select id, seq, "table", "from", "to", on_update, on_delete, "match" from pragma_foreign_key_list(?)', $name));
            sort($keys);

            preg_match_all('/\bcollate\s+["\'`]?(\w+)/i', $sql, $collations);
            preg_match_all('/\bas\s*\(((?:[^()]|\((?:[^()]|\([^()]*\))*\))*)\)(\s*stored)?/i', $sql, $generated, PREG_SET_ORDER);
            preg_match_all('/\bcheck\s*\(((?:[^()]|\((?:[^()]|\([^()]*\))*\))*)\)/i', $sql, $checks);

            $snapshot["table {$name}"] = [
                'options' => [$table['type'], $table['wr'], $table['strict']],
                'columns' => $columns,
                'indexes' => $indexes,
                'foreignKeys' => $keys,
                // 2.3: without AUTOINCREMENT a lone integer primary key gains it.
                'autoincrement' => preg_match('/\bautoincrement\b/i', $sql) === 1
                    || ($lonePrimary && array_filter($columns, fn (array $column): bool => $column['pk'] !== '0' && $column['type'] === 'integer') !== []),
                'collations' => array_map('strtolower', $collations[1]),
                'generated' => array_map(fn (array $match): array => [$match[1], isset($match[2])], $generated),
                'checks' => $checks[1],
            ];
        }

        return $snapshot;
    }
}
