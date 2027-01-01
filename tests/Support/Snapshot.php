<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use RuntimeException;

/**
 * The native catalog of a database, without our reader: the evidence a round
 * trip compares. Only the differences of section 2.3 may be normalised, in
 * expected(), each with a comment naming it.
 *
 * An engine adds an arm here. One that runs a program must check its exit code.
 */
final class Snapshot
{
    /**
     * @param  bool  $source  Applies section 2.3, giving what a load of this database must look like.
     *                        A loaded database is taken as it is.
     * @return array<array-key, mixed> Never empty, so that two failed snapshots cannot compare equal.
     */
    public static function of(TestDatabase $database, bool $source = false): array
    {
        $connection = DB::connection($database->connection);

        $snapshot = match ($database->engine) {
            'sqlite' => self::sqlite($connection, $source),
            'mysql', 'mariadb' => $source
                ? MySqlSnapshot::expected(MySqlSnapshot::of($connection), $database->engine === 'mariadb')
                : MySqlSnapshot::of($connection),
            'pgsql' => self::pgsql($connection, $source),
            'sqlsrv' => $source ? SqlServerSnapshot::expected(SqlServerSnapshot::of($connection)) : SqlServerSnapshot::of($connection),
            default => throw new InvalidArgumentException("No snapshot for [{$database->engine}] yet."),
        };

        if ($snapshot === []) {
            throw new RuntimeException("The snapshot of [{$database->name}] is empty.");
        }

        return $snapshot;
    }

    /** A name as pg_dump writes it. */
    private const string NAME = '(?:"(?:[^"]++|"")++"|[a-z_][a-z0-9_$]*+)';

    /**
     * pg_dump's statements, one entry for each object, in an order of their own.
     *
     * @return list<string>
     */
    private static function pgsql(Connection $connection, bool $source): array
    {
        $migrations = $connection->getTablePrefix().'migrations';
        $dump = self::pgDump($connection, [
            '--schema-only',
            '--encoding=UTF8',
            // 2.3: grants and owners, and tablespaces.
            '--no-owner',
            '--no-privileges',
            '--no-tablespaces',
            // The loader records migrations in a table of its own, which is not part of the structure.
            "--exclude-table=*.{$migrations}",
            "--exclude-table=*.{$migrations}_id_seq",
        ]);

        // What follows the last object, and the random key newer releases wrap a dump in.
        $dump = (string) preg_replace('/^(?:--\n-- PostgreSQL database dump complete\n--|\\\\(?:un)?restrict .*|SET default_tablespace = .*)\n/m', '', $dump);
        $chunks = preg_split('/^--\n-- (?:Data for )?Name: .*\n--\n/m', $dump) ?: [];
        $method = 'heap';
        $statements = [];

        foreach ($chunks as $number => $chunk) {
            // pg_dump sets the access method of the tables that follow, wherever it changes.
            $next = preg_match_all('/^SET default_table_access_method = (\S+);$/m', $chunk, $matches) > 0 ? end($matches[1]) : $method;
            $chunk = trim((string) preg_replace('/^SET default_table_access_method = .*$/m', '', $chunk));

            // What precedes the first object sets up the session. 2.3: the list of installed extensions,
            // which a loaded database cannot share with its source.
            if ($number > 0 && $chunk !== '' && preg_match('/^(?:CREATE|COMMENT ON) EXTENSION /', $chunk) !== 1) {
                $statements[] = str_starts_with($chunk, 'CREATE TABLE ') ? "{$chunk}\n-- access method {$method}" : $chunk;
            }

            $method = $next;
        }

        if ($source) {
            $statements = self::pgsqlExpected($statements);
        }

        sort($statements, SORT_STRING);

        return $statements;
    }

    /**
     * The server's own pg_dump, in the container that publishes the port.
     *
     * @param  list<string>  $options
     */
    private static function pgDump(Connection $connection, array $options): string
    {
        $port = $connection->getConfig('port');

        if (! is_int($port)) {
            throw new RuntimeException('The PostgreSQL connection has no port.');
        }

        $found = Process::timeout(60)->run(['docker', 'ps', '-q', '--filter', "publish={$port}"])->throw()->output();
        $containers = preg_split('/\s+/', $found, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($containers) !== 1) {
            throw new RuntimeException("Expected one container publishing port {$port}.");
        }

        return Process::timeout(120)
            ->run(['docker', 'exec', $containers[0], 'pg_dump', '-U', 'phema', ...$options, $connection->getDatabaseName()])
            ->throw()
            ->output();
    }

    /**
     * What a load of the source must look like: the differences of section 2.3.
     *
     * @param  list<string>  $statements
     * @return list<string>
     */
    private static function pgsqlExpected(array $statements): array
    {
        $name = self::NAME;
        $unquoted = fn (string $written): string => str_starts_with($written, '"') ? str_replace('""', '"', substr($written, 1, -1)) : $written;
        $quoted = fn (string $plain): string => preg_match('/^[a-z_][a-z0-9_$]*$/', $plain) === 1 ? $plain : '"'.str_replace('"', '""', $plain).'"';
        $sequences = [];
        $unlimited = [];
        $expected = [];

        foreach ($statements as $statement) {
            // 2.3: comments on indexes and constraints.
            if (preg_match('/^COMMENT ON (?:INDEX|CONSTRAINT) /', $statement) === 1) {
                continue;
            }

            // 2.3: owned sequence names, identity sequences included.
            if (preg_match("/^ALTER SEQUENCE ({$name})\\.({$name}) OWNED BY {$name}\\.({$name})\\.({$name});$/", $statement, $match) === 1) {
                $sequences["{$match[1]}.{$match[2]}"] = "{$match[1]}.".$quoted($unquoted($match[3]).'_'.$unquoted($match[4]).'_seq');
            }

            if (preg_match("/^ALTER TABLE ({$name})\\.({$name}) ALTER COLUMN ({$name}) ADD GENERATED [^(]*+\\(\\n    SEQUENCE NAME ({$name}\\.{$name})\\n/", $statement, $match) === 1) {
                $sequences[$match[4]] = "{$match[1]}.".$quoted($unquoted($match[2]).'_'.$unquoted($match[3]).'_seq');
            }

            if (preg_match("/^CREATE TABLE ({$name}\\.({$name})) \\(\\n/", $statement, $match) === 1) {
                [, $qualified, $table] = $match;
                $lines = explode("\n", $statement);
                $constraints = [];

                foreach ($lines as $number => $line) {
                    // 2.3: a time type without precision is written with 6, its default.
                    $line = (string) preg_replace("/^(    {$name} (?:timestamp|time)) (with(?:out)? time zone)/", '$1(6) $2', $line);

                    // 2.3: varchar without a length becomes text, and so does the cast of its default.
                    if (preg_match("/^    ({$name}) character varying(?!\\(|\\[)/", $line, $column) === 1) {
                        $unlimited[$qualified][] = $column[1];
                        $line = str_replace('::character varying', '::text', (string) preg_replace('/ character varying/', ' text', $line, 1));
                    }

                    // 2.3: check constraint names. A loaded one is what Laravel's inline check is called.
                    $line = (string) preg_replace_callback(
                        "/^(    CONSTRAINT ){$name}( CHECK \\(\\(\\(({$name})\\)::text )/",
                        fn (array $check): string => $check[1].$quoted($unquoted($table).'_'.$unquoted($check[3]).'_check').$check[2],
                        $line,
                    );

                    // 2.3: the names of the NOT NULL constraints of PostgreSQL 18.
                    $lines[$number] = (string) preg_replace("/ CONSTRAINT {$name} NOT NULL/", ' NOT NULL', $line);

                    if (str_starts_with($lines[$number], '    CONSTRAINT ')) {
                        $constraints[$number] = rtrim($lines[$number], ',');
                    }
                }

                // pg_dump lists the constraints by name, which the renaming may have changed.
                if ($constraints !== []) {
                    $sorted = array_values($constraints);
                    sort($sorted, SORT_STRING);
                    array_splice($lines, array_key_first($constraints), count($sorted), explode("\n", implode(",\n", $sorted)));
                }

                $statement = implode("\n", $lines);
            }

            // 2.3: primary key names.
            $statement = (string) preg_replace_callback(
                "/^(ALTER TABLE (?:ONLY )?{$name}\\.({$name})\\n    ADD CONSTRAINT ){$name}( PRIMARY KEY )/",
                fn (array $key): string => $key[1].$quoted($unquoted($key[2]).'_pkey').$key[3],
                $statement,
            );

            // 2.3: a plain unique index becomes a unique constraint.
            $statement = (string) preg_replace(
                "/^CREATE UNIQUE INDEX ({$name}) ON ({$name}\\.{$name}) USING btree \\((.*)\\)( NULLS NOT DISTINCT)?;$/",
                "ALTER TABLE ONLY $2\n    ADD CONSTRAINT $1 UNIQUE$4 ($3);",
                $statement,
            );

            $expected[] = $statement;
        }

        return array_map(function (string $statement) use ($sequences, $unlimited, $name): string {
            foreach ($sequences as $old => $new) {
                $statement = (string) preg_replace('/(?<![\w$"])'.preg_quote($old, '/').'(?![\w$"])/', $new, $statement);
            }

            // 2.3: an index on a column that became text has no cast to text to show.
            if (preg_match("/^CREATE INDEX {$name} ON ({$name}\\.{$name}) /", $statement, $match) === 1) {
                foreach ($unlimited[$match[1]] ?? [] as $column) {
                    $statement = str_replace("({$column})::text", $column, $statement);
                }
            }

            return $statement;
        }, $expected);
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
    private static function sqlite(Connection $connection, bool $source): array
    {
        $snapshot = [];
        $prefix = $connection->getTablePrefix();

        foreach (self::rows($connection, "select type, name, sql from sqlite_master where type in ('view', 'trigger') order by name") as $object) {
            $snapshot["{$object['type']} {$object['name']}"] = $object['sql'];
        }

        // The loader records migrations in a table of its own, which is not part of the structure.
        foreach (self::rows($connection, "select name, type, wr, strict from pragma_table_list where schema = 'main' and name not like 'sqlite\_%' escape '\' order by name") as $table) {
            $name = $table['name'];

            if ($name === $prefix.'migrations') {
                continue;
            }

            // Laravel puts the prefix into index names only when told to.
            $indexable = $connection->getConfig('prefix_indexes') ? $name : substr($name, strlen($prefix));
            $columns = self::rows($connection, 'select name, type, "notnull", dflt_value, pk, hidden from pragma_table_xinfo(?) order by cid', $name);
            $sql = $connection->scalar('select sql from sqlite_master where name = ?', [$name]);
            $words = self::words(is_string($sql) ? $sql : '');
            $indexes = [];
            $primary = [];

            foreach ($columns as $position => $column) {
                // The pragma upper-cases the standard names, however they were written (2.3: case).
                $columns[$position]['type'] = strtolower($column['type']);

                if ($column['pk'] !== '0') {
                    $primary[] = $position;
                }
            }

            foreach (self::rows($connection, 'select name, "unique", origin, partial from pragma_index_list(?)', $name) as $index) {
                $parts = array_map(
                    // Collation names ignore case.
                    fn (array $part): array => ['coll' => strtolower($part['coll'])] + $part,
                    self::rows($connection, 'select name, "desc", coll from pragma_index_xinfo(?) where key = 1 order by seqno', $index['name']),
                );
                // SQLite numbers the indexes it names itself in the order of the text.
                $indexName = match (true) {
                    $index['origin'] === 'pk' => 'primary',
                    // 2.3: an inline UNIQUE gets the name Laravel would give it.
                    $source && $index['origin'] === 'u' => str_replace(['-', '.'], '_', strtolower($indexable.'_'.implode('_', array_column($parts, 'name')).'_unique')),
                    default => $index['name'],
                };
                $origin = $source && $index['origin'] === 'u' ? 'c' : $index['origin'];
                $indexes[$indexName] = [$origin, $index['unique'], $index['partial'], $parts];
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
            $autoincrement = in_array('autoincrement', $words, true);
            // A lone integer key without an index of its own is the rowid.
            $rowid = count($primary) === 1 && ! isset($indexes['primary']) && $columns[$primary[0]]['type'] === 'integer';

            if ($source) {
                foreach ($columns as $position => $column) {
                    // 2.3: int, tinyint, smallint, mediumint and bigint become integer.
                    if ($column['pk'] === '0' && in_array($column['type'], ['int', 'tinyint', 'smallint', 'mediumint', 'bigint'], true)) {
                        $columns[$position]['type'] = 'integer';
                    }
                }

                // 2.3: INTEGER PRIMARY KEY becomes bigIncrements, which says "not null" and AUTOINCREMENT.
                if ($rowid) {
                    $columns[$primary[0]]['notnull'] = '1';
                    $autoincrement = true;
                }
            }

            $snapshot["table {$name}"] = [
                'options' => [$table['type'], $table['wr'], $table['strict']],
                'columns' => $columns,
                'indexes' => $indexes,
                'foreignKeys' => $keys,
                'autoincrement' => $autoincrement,
                'collations' => $table['type'] === 'table' ? self::collations($connection, $name, array_column($columns, 'name')) : [],
                'generated' => self::clauses($words, 'as'),
                'checks' => self::clauses($words, 'check'),
                // Nothing else shows these.
                'clauses' => array_map(fn (string $word): int => count(array_keys($words, $word, true)), ['conflict', 'deferrable', 'initially']),
            ];
        }

        return $snapshot;
    }

    /**
     * The tokens of a statement without comments; bare words in lower case,
     * quoted text as written, so that neither passes for the other.
     *
     * @return list<string>
     */
    private static function words(string $sql): array
    {
        preg_match_all('~(?<comment>--[^\n]*+|/\*(?:[^*]++|\*(?!/))*+\*/)|(?<quoted>\'(?:[^\']++|\'\')*+\'|"(?:[^"]++|"")*+"|`[^`]*+`|\[[^\]]*+\])|(?<word>\w++)|(?<punct>\S)~s', $sql, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $words = [];

        foreach ($matches as $match) {
            $word = $match['quoted'] ?? $match['punct'] ?? (isset($match['word']) ? strtolower($match['word']) : null);

            if ($word !== null) {
                $words[] = $word;
            }
        }

        return $words;
    }

    /**
     * Every "keyword (...)", parentheses to any depth.
     *
     * @param  list<string>  $words
     * @return list<string> Followed by "stored" where the text says so.
     */
    private static function clauses(array $words, string $keyword): array
    {
        $clauses = [];

        foreach ($words as $start => $word) {
            if ($word !== $keyword || ($words[$start + 1] ?? null) !== '(') {
                continue;
            }

            $depth = 0;

            for ($at = $start + 1; $at < count($words); $at++) {
                $depth += match ($words[$at]) {
                    '(' => 1,
                    ')' => -1,
                    default => 0,
                };

                if ($depth === 0) {
                    break;
                }
            }

            $clause = implode(' ', array_slice($words, $start + 2, $at - $start - 2));
            $clauses[] = ($words[$at + 1] ?? null) === 'stored' ? "{$clause} stored" : $clause;
        }

        return $clauses;
    }

    /**
     * SQLite tells a column's collation only through an index on it.
     *
     * @param  list<string>  $columns
     * @return list<string>
     */
    private static function collations(Connection $connection, string $table, array $columns): array
    {
        $quoted = fn (string $name): string => '"'.str_replace('"', '""', $name).'"';
        $collations = [];
        $connection->beginTransaction();

        try {
            foreach ($columns as $column) {
                $connection->statement("create index snapshot_probe on {$quoted($table)} ({$quoted($column)})");
                $probe = self::rows($connection, "select coll from pragma_index_xinfo('snapshot_probe') where key = 1");
                $collations[] = strtolower($probe[0]['coll'] ?? '');
                $connection->statement('drop index snapshot_probe');
            }
        } finally {
            $connection->rollBack();
        }

        return $collations;
    }
}
