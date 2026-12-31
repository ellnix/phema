<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use PDO;
use RuntimeException;

/**
 * What a MySQL or MariaDB server itself says a database holds, without our
 * reader. of() hides nothing but the order of indexes; expected() turns the
 * snapshot of a dumped database into the one the loaded database has to equal.
 */
final class MySqlSnapshot
{
    private const string KEY_LINE = '/^  (?:(?:UNIQUE|FULLTEXT|SPATIAL|VECTOR) )?(?:KEY|CONSTRAINT) /';

    /** @var array<string, array{int, int}> MariaDB's display width, signed and unsigned. */
    private const array WIDTHS = [
        'tinyint' => [4, 3],
        'smallint' => [6, 5],
        'mediumint' => [9, 8],
        'int' => [11, 10],
        'bigint' => [20, 20],
    ];

    /**
     * @return array<string, array<string, mixed>> By object.
     */
    public static function of(Connection $connection): array
    {
        if (! $connection instanceof MySqlConnection) {
            throw new RuntimeException('Not a MySQL or MariaDB connection.');
        }

        $snapshot = [];
        // The loader records migrations in a table of its own, which is not part of the structure.
        $tables = self::rows($connection, 'select table_name as name, table_type as type from information_schema.tables where table_schema = database() and table_name <> ? order by table_name', $connection->getTablePrefix().'migrations');

        foreach ($tables as $table) {
            $snapshot[($table['type'] === 'VIEW' ? 'view ' : 'table ').$table['name']] = $table['type'] === 'VIEW'
                ? ['create' => self::create($connection, 'view', (string) $table['name'])]
                : self::table($connection, (string) $table['name']);
        }

        foreach (self::rows($connection, 'select trigger_name as name, event_object_table as on_table, action_timing as timing, event_manipulation as event, action_statement as body from information_schema.triggers where trigger_schema = database() order by trigger_name') as $trigger) {
            $snapshot["trigger {$trigger['name']}"] = $trigger;
        }

        foreach (self::rows($connection, 'select routine_type as type, routine_name as name, dtd_identifier as returns_type, routine_definition as body from information_schema.routines where routine_schema = database() order by routine_type, routine_name') as $routine) {
            $snapshot["routine {$routine['type']} {$routine['name']}"] = $routine;
        }

        foreach (self::rows($connection, 'select event_name as name, interval_value as every, interval_field as unit, event_definition as body from information_schema.events where event_schema = database() order by event_name') as $event) {
            $snapshot["event {$event['name']}"] = $event;
        }

        return $snapshot;
    }

    /**
     * Section 2.3 of the design, applied to the dumped side only.
     *
     * @param  array<string, array<string, mixed>>  $source
     * @return array<string, array<string, mixed>>
     */
    public static function expected(array $source, bool $maria): array
    {
        foreach ($source as $name => $object) {
            if (! str_starts_with($name, 'table ')) {
                continue;
            }

            /** @var array{create: list<string>, columns: list<array<string, ?string>>, hashless: list<string>} $object */
            $innodb = preg_grep('/^\) ENGINE=InnoDB\b/', $object['create']) !== [];
            $lines = [];

            foreach ($object['create'] as $line) {
                if (preg_match('/^  `/', $line) === 1) {
                    // Integer display width, except tinyint(1); a counting one loses it too.
                    $line = (string) preg_replace_callback(
                        '/^(  `(?:[^`]|``)+` )(tinyint|smallint|mediumint|int|bigint)(?:\((\d+)\))?( unsigned)?/',
                        fn (array $m): string => $m[1].self::width($m[2], $m[3] ?? '', ($m[4] ?? '') !== '', str_contains($line, ' AUTO_INCREMENT'), $maria).($m[4] ?? ''),
                        $line,
                    );
                    // Column options that InnoDB ignores.
                    $line = (string) preg_replace('/ \/\*!\d+ (?:COLUMN_FORMAT|STORAGE) \w+ \*\//', '', $line);
                } elseif (preg_match(self::KEY_LINE, $line) === 1 || str_starts_with($line, '  PRIMARY KEY ')) {
                    // Comments on indexes and constraints.
                    $line = (string) preg_replace("/ COMMENT '(?:[^']|'')*'$/", '', $line);

                    // Index options that InnoDB ignores.
                    if ($innodb) {
                        $line = (string) preg_replace('/ KEY_BLOCK_SIZE=\d+| USING BTREE\b/', '', $line);

                        foreach ($object['hashless'] as $index) {
                            // The primary key's line names no index.
                            if (str_contains($line, $index === '`PRIMARY`' ? 'PRIMARY KEY (' : "KEY {$index} (")) {
                                $line = str_replace(' USING HASH', '', $line);
                            }
                        }
                    }

                    // MariaDB treats RESTRICT and NO ACTION alike.
                    if ($maria) {
                        $line = (string) preg_replace('/ ON (?:DELETE|UPDATE) (?:RESTRICT|NO ACTION)/', '', $line);
                    }
                } elseif (str_starts_with($line, ') ')) {
                    // Counters and start values, and storage.
                    $line = (string) preg_replace('~ AUTO_INCREMENT=\d+| /\*!\d+ AUTOEXTEND_SIZE=\d+ \*/~', '', $line);
                }

                $lines[] = $line;
            }

            foreach ($object['columns'] as &$column) {
                $column['column_type'] = (string) preg_replace_callback(
                    '/^(tinyint|smallint|mediumint|int|bigint)(?:\((\d+)\))?( unsigned)?/',
                    fn (array $m): string => self::width($m[1], $m[2] ?? '', ($m[3] ?? '') !== '', str_contains((string) $column['extra'], 'auto_increment'), $maria).($m[3] ?? ''),
                    (string) $column['column_type'],
                );
            }
            unset($column);

            $source[$name] = [...$object, 'create' => self::unordered($lines), 'columns' => $object['columns']];
        }

        return $source;
    }

    private static function width(string $type, string $width, bool $unsigned, bool $counts, bool $maria): string
    {
        if ($type === 'tinyint' && $width === '1' && ! $counts) {
            return 'tinyint(1)';
        }

        return $maria ? $type.'('.self::WIDTHS[$type][(int) $unsigned].')' : $type;
    }

    /**
     * @return array<string, mixed>
     */
    private static function table(MySqlConnection $connection, string $table): array
    {
        $maria = $connection->isMaria();
        $srid = $maria ? '' : ', srs_id';
        $columns = self::rows($connection, "select column_name as name, ordinal_position as position, column_default, is_nullable, column_type, character_set_name, collation_name, extra, column_comment, generation_expression{$srid} from information_schema.columns where table_schema = database() and table_name = ? order by ordinal_position", $table);
        $defaults = [];

        foreach ($columns as $column) {
            // What the catalog shows of a literal may be incomplete; this is what the server applies.
            $default = $column['column_default'];
            $literal = $default !== null && ($maria
                ? preg_match("/^(?:'.*'|-?[\d.]+(?:e-?\d+)?)$/s", $default) === 1
                : ! str_contains((string) $column['extra'], 'DEFAULT_GENERATED'));

            if ($literal) {
                $name = '`'.str_replace('`', '``', (string) $column['name']).'`';
                $from = '`'.str_replace('`', '``', $table).'`';
                $defaults[(string) $column['name']] = self::rows($connection, "select hex(default({$name})) as value from {$from} right join (select 1) as phema_one on 1 = 0")[0]['value'];
            }
        }

        return [
            'create' => self::unordered(explode("\n", self::create($connection, 'table', $table))),
            'columns' => $columns,
            'defaults' => $defaults,
            // SHOW CREATE TABLE leaves the SRID out on MariaDB.
            'srids' => $maria ? self::rows($connection, 'select g_geometry_column as name, srid from information_schema.geometry_columns where f_table_schema = database() and f_table_name = ? order by g_geometry_column', $table) : [],
            // Indexes written "USING HASH" that the server keeps as trees.
            'hashless' => array_map(
                fn (array $row): string => '`'.str_replace('`', '``', (string) $row['name']).'`',
                self::rows($connection, "select distinct index_name as name from information_schema.statistics where table_schema = database() and table_name = ? and index_type = 'BTREE' order by index_name", $table),
            ),
        ];
    }

    private static function create(MySqlConnection $connection, string $kind, string $name): string
    {
        $row = self::rows($connection, "show create {$kind} `".str_replace('`', '``', $name).'`')[0];
        $create = array_values($row)[1] ?? null;

        if ($create === null) {
            throw new RuntimeException("No definition of [{$name}].");
        }

        return str_replace('`'.$connection->getDatabaseName().'`.', '', $create);
    }

    /**
     * Index and constraint lines as a set, after everything else: their order is not preserved.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private static function unordered(array $lines): array
    {
        $keys = [];
        $others = [];

        foreach ($lines as $line) {
            $line = rtrim($line, ',');

            if (preg_match(self::KEY_LINE, $line) === 1) {
                $keys[] = $line;
            } else {
                $others[] = $line;
            }
        }

        sort($keys);

        return [...$others, ...$keys];
    }

    /**
     * @return array<mixed>
     */
    private static function unparsed(MySqlConnection $connection, string $sql): array
    {
        $pdo = $connection->getPdo();
        $emulated = $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES);
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);

        try {
            $statement = $pdo->query($sql);

            if ($statement === false) {
                throw new RuntimeException("Could not run [{$sql}].");
            }

            return $statement->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, $emulated);
        }
    }

    /**
     * @return list<array<string, ?string>>
     */
    private static function rows(MySqlConnection $connection, string $sql, string ...$bindings): array
    {
        $rows = [];

        // A statement without bindings may have names in it, which PDO's parser would rewrite before PHP 8.4.
        $found = $bindings === [] ? self::unparsed($connection, $sql) : $connection->select($sql, $bindings, false);

        foreach ($found as $row) {
            $values = [];

            foreach ((array) $row as $key => $value) {
                $values[strtolower((string) $key)] = is_scalar($value) ? (string) $value : null;
            }

            $rows[] = $values;
        }

        return $rows;
    }
}
