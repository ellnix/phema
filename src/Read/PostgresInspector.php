<?php

declare(strict_types=1);

namespace Phema\Read;

use Closure;
use Illuminate\Database\Connection;
use Phema\Model\Index;
use Phema\Model\Problem;
use Phema\SessionSettings;
use RuntimeException;
use WeakMap;

/**
 * Reads the PostgreSQL catalogs for one schema, the server's current_schema().
 *
 * Every query covers all tables at once. Settings that only newer servers have
 * are read through to_jsonb(), so one statement serves PostgreSQL 14 to 18.
 *
 * @phpstan-type ColumnRow object{table: string, oid: string, attnum: int, name: string, quoted: string,
 *     type: string, label: string, typname: string, type_schema: string, type_extension: ?string,
 *     notnull: bool, identity: string, generation: string, expression: ?string, collation: ?string,
 *     foreign_collation: bool, storage: bool, compression: bool, statistics: bool, options: bool,
 *     persistence: string}
 * @phpstan-type SequenceRow object{oid: string, name: string, local: bool, typname: string, start: int,
 *     increment: int, min: int, max: int, cache: int, cycle: bool, persistence: string, commented: bool,
 *     owner: ?string, owner_table: ?string, deptype: ?string, owner_extension: bool}
 * @phpstan-type IndexRow object{table: string, name: string, method: string, method_extension: ?string,
 *     unique: bool, primary: bool, exclusion: bool, valid: bool, predicate: bool, expression: ?string,
 *     keys: int, attributes: int, nulls_not_distinct: bool, options: bool, deferrable: ?bool, deferred: ?bool,
 *     column: ?string, typname: ?string, type_extension: ?string, opclass: ?string,
 *     opclass_default: ?bool, opclass_extension: ?string, direction: ?int, own_collation: bool,
 *     column_options: bool}
 */
final class PostgresInspector implements Inspector
{
    /** The tables everything else is read for. */
    private const string TABLES = <<<'SQL'
        with tables as (
            select c.oid, c.relname, c.relpersistence, c.relispartition
            from pg_class c join pg_namespace n on n.oid = c.relnamespace
            where n.nspname = current_schema() and c.relkind in ('r', 'p')
                and not exists (select 1 from pg_depend e where e.classid = 'pg_class'::regclass and e.objid = c.oid and e.deptype = 'e')
        )
        SQL;

    /** The extensions the loader creates from the column types of a table. */
    private const array LOADED_EXTENSIONS = ['postgis', 'vector'];

    /** Built-in objects, which every database has, have lower oids than this. */
    private const int FIRST_USER_OID = 16384;

    /** Names a type of another schema could pass for, where the search path makes it print bare. */
    private const array KNOWN_TYPES = [
        'int2', 'int4', 'int8', 'bool', 'float4', 'float8', 'numeric', 'bpchar', 'varchar', 'text', 'date', 'timestamp',
        'timestamptz', 'time', 'timetz', 'json', 'jsonb', 'bytea', 'uuid', 'inet', 'macaddr', 'tsvector',
        'geometry', 'geography', 'vector',
    ];

    private const array BUILTIN_METHODS = ['btree', 'hash', 'gist', 'gin', 'spgist', 'brin'];

    private const array SEQUENCE_LIMITS = ['int2' => 32767, 'int4' => 2147483647, 'int8' => PHP_INT_MAX];

    private const array OBJECTS = [
        'view' => ['view', 'views are not supported'],
        'materialized_view' => ['view', 'materialized views are not supported'],
        'foreign_table' => ['table', 'is a foreign table'],
        'relation' => ['relation', 'is a relation of an unknown kind'],
        'enum' => ['type', 'enum types are not supported'],
        'domain' => ['type', 'domains are not supported'],
        'composite' => ['type', 'composite types are not supported'],
        'range' => ['type', 'range types are not supported'],
        'type' => ['type', 'custom types are not supported'],
        'function' => ['function', 'functions are not supported'],
        'aggregate' => ['function', 'aggregate functions are not supported'],
        'window' => ['function', 'window functions are not supported'],
        'procedure' => ['procedure', 'procedures are not supported'],
        'routine' => ['function', 'is a routine of an unknown kind'],
        'operator' => ['operator', 'custom operators are not supported'],
        'opclass' => ['opclass', 'operator classes are not supported'],
        'opfamily' => ['opfamily', 'operator families are not supported'],
        'collation' => ['collation', 'custom collations are not supported'],
        'conversion' => ['conversion', 'conversions are not supported'],
        'tsconfig' => ['tsconfig', 'text search configurations are not supported'],
        'tsdictionary' => ['tsdictionary', 'text search dictionaries are not supported'],
        'tsparser' => ['tsparser', 'text search parsers are not supported'],
        'tstemplate' => ['tstemplate', 'text search templates are not supported'],
        'statistics' => ['statistics', 'extended statistics are not supported'],
        'publication' => ['publication', 'publishes every table of the schema'],
    ];

    /**
     * What has been read, by connection and query: the public methods need
     * much of the same, and each query is a round trip.
     *
     * @var WeakMap<Connection, array<string, list<mixed>>>
     */
    private WeakMap $read;

    public function __construct()
    {
        $this->read = new WeakMap;
    }

    public function indexes(Connection $connection): array
    {
        return $this->reading($connection, function () use ($connection): array {
            $problems = [];

            return $this->readIndexes($connection, $this->columns($connection), $problems);
        });
    }

    public function columnFacts(Connection $connection): array
    {
        return $this->reading($connection, function () use ($connection): array {
            $problems = [];
            $columns = $this->columns($connection);
            $enums = $this->constraints($connection, $columns, $problems)['enums'];

            return $this->readColumns($connection, $columns, $enums, $problems);
        });
    }

    public function foreignKeyFacts(Connection $connection): array
    {
        return $this->reading($connection, function () use ($connection): array {
            $problems = [];

            return $this->constraints($connection, $this->columns($connection), $problems)['foreignKeys'];
        });
    }

    /**
     * PostgreSQL tables have no engine or collation, and Laravel reads the comment.
     */
    public function tableFacts(Connection $connection): array
    {
        return [];
    }

    public function problems(Connection $connection): array
    {
        return $this->reading($connection, function () use ($connection): array {
            $problems = [];
            $columns = $this->columns($connection);
            $enums = $this->constraints($connection, $columns, $problems)['enums'];

            $this->readColumns($connection, $columns, $enums, $problems);
            $this->readIndexes($connection, $columns, $problems);
            $this->tableProblems($connection, $problems);
            $this->attachmentProblems($connection, $problems);

            return [...array_values($problems), ...$this->objectProblems($connection)];
        });
    }

    /**
     * @return array<string, array<int, ColumnRow>> By table name, then column number.
     */
    private function columns(Connection $connection): array
    {
        /** @var list<ColumnRow> $rows */
        $rows = $this->select($connection, self::TABLES.<<<'SQL'
            select t.relname as "table", t.oid::text as oid, a.attnum, a.attname as name, quote_ident(a.attname) as quoted,
                format_type(a.atttypid, a.atttypmod) as type, format_type(a.atttypid, -1) as label, y.typname,
                yn.nspname as type_schema,
                (select x.extname from pg_depend d join pg_extension x on x.oid = d.refobjid
                    where d.classid = 'pg_type'::regclass and d.objid = y.oid and d.deptype = 'e'
                        and d.refclassid = 'pg_extension'::regclass) as type_extension,
                a.attnotnull as notnull, a.attidentity as identity, a.attgenerated as generation,
                pg_get_expr(f.adbin, f.adrelid) as expression,
                case when a.attcollation <> y.typcollation then l.collname end as collation,
                coalesce(a.attcollation <> y.typcollation and ln.nspname not in ('pg_catalog', current_schema()), false) as foreign_collation,
                a.attstorage <> y.typstorage as storage, a.attcompression::text <> '' as compression,
                coalesce(to_jsonb(a) ->> 'attstattarget', '-1') <> '-1' as statistics,
                -- Current minor releases note a "pg_attver" of their own, which is no option.
                exists (select 1 from unnest(a.attoptions) o(entry) where o.entry not like 'pg_attver=%') as options,
                t.relpersistence as persistence
            from tables t
            join pg_attribute a on a.attrelid = t.oid and a.attnum > 0 and not a.attisdropped
            join pg_type y on y.oid = a.atttypid
            join pg_namespace yn on yn.oid = y.typnamespace
            left join pg_attrdef f on f.adrelid = t.oid and f.adnum = a.attnum
            left join pg_collation l on l.oid = a.attcollation
            left join pg_namespace ln on ln.oid = l.collnamespace
            order by t.relname, a.attnum
            SQL);

        $columns = [];

        foreach ($rows as $row) {
            $table = $this->unprefixed($connection, $row->table);

            if ($table !== null) {
                $columns[$table][$row->attnum] = $row;
            }
        }

        return $columns;
    }

    /**
     * @param  array<string, array<int, ColumnRow>>  $columns
     * @param  array<string, array<int, list<string>>>  $enums  By table name, then column number.
     * @param  array<string, Problem>  $problems
     * @return array<string, array<string, array{default?: ?string, defaultIsExpression?: bool, autoIncrement: bool, identity: 'always'|'by default'|null, collation: ?string, generated?: ?string, stored?: bool, enum?: list<string>}>>
     */
    private function readColumns(Connection $connection, array $columns, array $enums, array &$problems): array
    {
        $sequences = $this->sequences($connection);
        [$uses, $users] = $this->sequenceUses($connection);
        $dependencies = $this->dependencies($connection);
        $reads = $this->columnsRead($connection);
        $used = [];
        $facts = [];

        foreach ($columns as $table => $ofTable) {
            $table = (string) $table;

            foreach ($ofTable as $number => $column) {
                $key = "{$column->oid}.{$number}";
                $problem = function (string $reason) use (&$problems, $table, $column): void {
                    $this->add($problems, 'column', $table, $column->name, $reason);
                };
                $option = function (string $name, string $reason) use (&$problems, $table, $column): void {
                    $this->add($problems, 'option', $table, "{$column->name}.{$name}", $reason);
                };

                $identity = match ($column->identity) {
                    'a' => 'always',
                    'd' => 'by default',
                    default => null,
                };

                if ($identity === null && $column->identity !== '') {
                    $problem("has an unknown kind of identity [{$column->identity}]");
                }

                if (! in_array($column->generation, ['', 's', 'v'], true)) {
                    $problem("has an unknown kind of generation [{$column->generation}]");
                }

                $counts = false;
                $default = null;
                $isExpression = false;

                if ($column->expression !== null && $column->generation === '') {
                    $drawsOn = $uses[$key] ?? [];
                    $sequence = count($drawsOn) === 1 ? ($sequences[$drawsOn[0]] ?? null) : null;

                    if ($sequence !== null && $sequence->owner === $key && $sequence->deptype === 'a'
                        && isset(self::SEQUENCE_LIMITS[$column->typname])
                        && preg_match("/^nextval\\('(?:[^']++|'')*+'::regclass\\)$/", $column->expression) === 1) {
                        $counts = true;
                        $used[$sequence->oid] = true;

                        foreach ($this->customised($sequence, $column) as $reason) {
                            $option('sequence', $reason);
                        }

                        if (count($users[$sequence->oid]) > 1) {
                            $option('sequence', "shares its sequence {$sequence->name} with other columns");
                        }
                    } else {
                        [$default, $isExpression] = $this->defaultValue($column->expression, $column);

                        if ($drawsOn !== []) {
                            $problem('takes its default from a sequence that it does not count on as a serial column does');
                        }
                    }
                }

                if ($identity !== null) {
                    foreach ($sequences as $sequence) {
                        if ($sequence->owner === $key && $sequence->deptype === 'i') {
                            $used[$sequence->oid] = true;

                            foreach ($this->customised($sequence, $column) as $reason) {
                                $option('sequence', $reason);
                            }
                        }
                    }
                }

                foreach ($dependencies[$key] ?? [] as [$object, $extension]) {
                    // Loading creates the extension of the column's own type, and with it all that is in it.
                    if ($extension === null || $extension !== $column->type_extension || ! in_array($extension, self::LOADED_EXTENSIONS, true)) {
                        $problem("has an expression that uses the {$object}, which loading does not create");
                    }
                }

                // It is written as text, and then the server adds and drops casts around it.
                foreach ($column->generation === '' ? [] : $reads[$key] ?? [] as $other) {
                    $read = $ofTable[$other] ?? null;

                    if ($read?->type === 'character varying' && $column->expression !== $read->quoted) {
                        $problem("computes from {$read->name}, a varchar without a length, which is written as text and would change the expression");
                    }
                }

                if (in_array($column->typname, self::KNOWN_TYPES, true) && $column->type_schema !== 'pg_catalog'
                    && ! in_array($column->type_extension, self::LOADED_EXTENSIONS, true)) {
                    $problem("uses the custom type {$column->type_schema}.{$column->typname}");
                }

                if ($column->foreign_collation) {
                    $problem("uses the collation {$column->collation} from another schema");
                }

                foreach ([
                    'storage' => [$column->storage, 'has a storage mode of its own'],
                    'compression' => [$column->compression, 'has a compression method of its own'],
                    'statistics' => [$column->statistics, 'has a statistics target of its own'],
                    'attributes' => [$column->options, 'has attribute options'],
                ] as $name => [$present, $reason]) {
                    if ($present) {
                        $option($name, $reason);
                    }
                }

                $fact = [
                    'autoIncrement' => $counts,
                    'identity' => $identity,
                    'collation' => $column->collation,
                ];

                // Laravel reports no default for a generated column.
                if ($column->expression !== null && $column->generation === '') {
                    $fact['default'] = $default;
                    $fact['defaultIsExpression'] = $isExpression;
                }

                // Laravel reads the expression of a generated column in the caller's session.
                if ($column->generation !== '') {
                    $fact['generated'] = $column->expression;
                    $fact['stored'] = $column->generation === 's';
                }

                if (isset($enums[$table][$number])) {
                    $fact['enum'] = $enums[$table][$number];
                }

                $facts[$table][$column->name] = $fact;
            }
        }

        foreach ($sequences as $sequence) {
            if (isset($used[$sequence->oid]) || ! $sequence->local || $sequence->owner_extension
                || ($sequence->owner_table !== null && $this->unprefixed($connection, $sequence->owner_table) === null)) {
                continue;
            }

            $this->add($problems, 'sequence', null, $sequence->name, 'sequences of their own are not supported');
        }

        return $facts;
    }

    /**
     * A value counts as a literal only if default() stores the very same thing:
     * Laravel writes every literal in quotes, which the server casts to the
     * column's type. Anything else is kept as SQL, which changes nothing.
     *
     * @param  ColumnRow  $column
     * @return array{string, bool} The value, and whether it is an expression.
     */
    private function defaultValue(string $expression, object $column): array
    {
        if (preg_match("/^'((?:[^']++|'')*+)'::".preg_quote($column->label, '/').'$/', $expression, $match) === 1) {
            return [str_replace("''", "'", $match[1]), false];
        }

        $bare = match ($column->typname) {
            'int4' => '/^(0|[1-9][0-9]*)$/',
            'numeric' => '/^[0-9]+\.[0-9]+$/',
            'bool' => '/^(true|false)$/',
            default => null,
        };

        return $bare !== null && preg_match($bare, $expression) === 1 ? [$expression, false] : [$expression, true];
    }

    /**
     * How a sequence differs from the one Laravel creates for the column.
     *
     * @param  SequenceRow  $sequence
     * @param  ColumnRow  $column
     * @return list<string>
     */
    private function customised(object $sequence, object $column): array
    {
        $reasons = [];

        if ($sequence->typname !== $column->typname || $sequence->start !== 1 || $sequence->increment !== 1
            || $sequence->min !== 1 || $sequence->max !== (self::SEQUENCE_LIMITS[$column->typname] ?? null)
            || $sequence->cache !== 1 || $sequence->cycle) {
            $reasons[] = 'has a sequence with options of its own';
        }

        if ($sequence->persistence !== $column->persistence) {
            $reasons[] = 'has a sequence that is logged differently from its table';
        }

        if ($sequence->commented) {
            $reasons[] = 'has a sequence with a comment';
        }

        return $reasons;
    }

    /**
     * The sequences of the current schema, and any that its columns draw on.
     *
     * @return array<string, SequenceRow> By oid.
     */
    private function sequences(Connection $connection): array
    {
        /** @var list<SequenceRow> $rows */
        $rows = $this->select($connection, self::TABLES.<<<'SQL'
            select s.oid::text as oid, s.relname as name, n.nspname = current_schema() as local, y.typname,
                q.seqstart as start, q.seqincrement as increment, q.seqmin as min, q.seqmax as max,
                q.seqcache as cache, q.seqcycle as cycle, s.relpersistence as persistence,
                obj_description(s.oid, 'pg_class') is not null as commented,
                o.refobjid::text || '.' || o.refobjsubid::text as owner, ot.relname as owner_table, o.deptype,
                coalesce(exists (select 1 from pg_depend e where e.classid = 'pg_class'::regclass and e.objid = ot.oid and e.deptype = 'e'), false) as owner_extension
            from pg_sequence q
            join pg_class s on s.oid = q.seqrelid
            join pg_namespace n on n.oid = s.relnamespace
            join pg_type y on y.oid = q.seqtypid
            left join pg_depend o on o.classid = 'pg_class'::regclass and o.objid = s.oid and o.deptype in ('a', 'i')
                and o.refclassid = 'pg_class'::regclass
            left join pg_class ot on ot.oid = o.refobjid
            where not exists (select 1 from pg_depend e where e.classid = 'pg_class'::regclass and e.objid = s.oid and e.deptype = 'e')
                and (n.nspname = current_schema() or exists (
                    select 1 from pg_depend u join pg_attrdef f on f.oid = u.objid
                    where u.classid = 'pg_attrdef'::regclass and u.refclassid = 'pg_class'::regclass and u.refobjid = s.oid
                        and f.adrelid in (select oid from tables)))
            order by s.relname
            SQL);

        return array_column($rows, null, 'oid');
    }

    /**
     * Which defaults, of any table, draw on which sequences.
     *
     * @return array{array<string, list<string>>, array<string, list<string>>} Sequences by column, and columns by sequence.
     */
    private function sequenceUses(Connection $connection): array
    {
        /** @var list<object{column: string, sequence: string}> $rows */
        $rows = $this->select($connection, <<<'SQL'
            select distinct f.adrelid::text || '.' || f.adnum::text as "column", s.oid::text as sequence
            from pg_attrdef f
            join pg_depend u on u.classid = 'pg_attrdef'::regclass and u.objid = f.oid and u.refclassid = 'pg_class'::regclass
            join pg_class s on s.oid = u.refobjid and s.relkind = 'S'
            SQL);

        $uses = [];
        $users = [];

        foreach ($rows as $row) {
            $uses[$row->column][] = $row->sequence;
            $users[$row->sequence][] = $row->column;
        }

        return [$uses, $users];
    }

    /**
     * What defaults and generated expressions use that a database does not
     * simply have: functions, types and the like that somebody created. Apart
     * from the sequences, which are read on their own.
     *
     * @return array<string, list<array{string, ?string}>> By column: each object and the extension it is part of.
     */
    private function dependencies(Connection $connection): array
    {
        /** @var list<object{column: string, object: string, extension: ?string}> $rows */
        $rows = $this->select($connection, self::TABLES.'select distinct f.adrelid::text || \'.\' || f.adnum::text as "column", '
            .'pg_describe_object(u.refclassid, u.refobjid, 0) as object, x.extname as extension '
            .'from tables t join pg_attrdef f on f.adrelid = t.oid '
            .'join pg_attribute a on a.attrelid = f.adrelid and a.attnum = f.adnum '
            // Before PostgreSQL 15 a generated column notes on itself what it uses.
            .'join pg_depend u on (u.classid = \'pg_attrdef\'::regclass and u.objid = f.oid) '
            .'or (u.classid = \'pg_class\'::regclass and u.objid = f.adrelid and u.objsubid = f.adnum) '
            .'left join pg_depend m on m.classid = u.refclassid and m.objid = u.refobjid and m.deptype = \'e\' '
            .'and m.refclassid = \'pg_extension\'::regclass '
            .'left join pg_extension x on x.oid = m.refobjid '
            .'where u.refobjid >= '.self::FIRST_USER_OID.' and ('
            .'u.refclassid in (\'pg_proc\'::regclass, \'pg_operator\'::regclass, \'pg_ts_config\'::regclass, \'pg_ts_dict\'::regclass) '
            .'or (u.refclassid = \'pg_type\'::regclass and u.refobjid <> a.atttypid) '
            .'or (u.refclassid = \'pg_collation\'::regclass and u.refobjid <> a.attcollation) '
            .'or (u.refclassid = \'pg_class\'::regclass and u.refobjid <> f.adrelid '
            .'and exists (select 1 from pg_class r where r.oid = u.refobjid and r.relkind <> \'S\'))) '
            .'order by 1, 2');

        $dependencies = [];

        foreach ($rows as $row) {
            $dependencies[$row->column][] = [$row->object, $row->extension];
        }

        return $dependencies;
    }

    /**
     * Which columns of its table a generated column computes from.
     *
     * @return array<string, list<int>> Column numbers by column.
     */
    private function columnsRead(Connection $connection): array
    {
        /** @var list<object{column: string, read: int}> $rows */
        $rows = $this->select($connection, self::TABLES.'select distinct f.adrelid::text || \'.\' || f.adnum::text as "column", u.refobjsubid as read '
            .'from tables t join pg_attrdef f on f.adrelid = t.oid '
            .'join pg_attribute a on a.attrelid = f.adrelid and a.attnum = f.adnum and a.attgenerated <> \'\' '
            .'join pg_depend u on (u.classid = \'pg_attrdef\'::regclass and u.objid = f.oid) '
            .'or (u.classid = \'pg_class\'::regclass and u.objid = f.adrelid and u.objsubid = f.adnum) '
            .'where u.refclassid = \'pg_class\'::regclass and u.refobjid = f.adrelid and u.refobjsubid not in (0, f.adnum) '
            .'order by 1, 2');

        $reads = [];

        foreach ($rows as $row) {
            $reads[$row->column][] = $row->read;
        }

        return $reads;
    }

    /**
     * @param  array<string, array<int, ColumnRow>>  $columns
     * @param  array<string, Problem>  $problems
     * @return array{enums: array<string, array<int, list<string>>>, foreignKeys: array<string, array<string, array{deferrable: 'immediate'|'deferred'|null, notValid: bool}>>}
     */
    private function constraints(Connection $connection, array $columns, array &$problems): array
    {
        /** @var list<object{table: string, name: string, type: string, attnum: ?int, expression: ?string, no_inherit: bool, validated: bool, enforced: bool, period: bool, deferrable: bool, deferred: bool, match: string, sets_columns: bool, partition_clone: bool}> $rows */
        $rows = $this->select($connection, self::TABLES.<<<'SQL'
            select t.relname as "table", c.conname as name, c.contype as type,
                case when cardinality(c.conkey) = 1 then c.conkey[1] end as attnum,
                pg_get_expr(c.conbin, c.conrelid) as expression, c.connoinherit as no_inherit, c.convalidated as validated,
                coalesce(to_jsonb(c) ->> 'conenforced', 'true') = 'true' as enforced,
                coalesce(to_jsonb(c) ->> 'conperiod', 'false') = 'true' as period,
                c.condeferrable as deferrable, c.condeferred as deferred, c.confmatchtype as match,
                coalesce(to_jsonb(c) ->> 'confdelsetcols', '') <> '' as sets_columns,
                exists (select 1 from pg_constraint p where p.oid = c.conparentid and p.conrelid = c.conrelid) as partition_clone
            from tables t
            join pg_constraint c on c.conrelid = t.oid
            order by t.relname, c.conname
            SQL);

        $enums = [];
        $foreignKeys = [];

        foreach ($rows as $row) {
            $table = $this->unprefixed($connection, $row->table);

            if ($table === null) {
                continue;
            }

            $column = $row->attnum === null ? null : ($columns[$table][$row->attnum] ?? null);
            $problem = function (string $kind, string $reason) use (&$problems, $table, $row): void {
                $this->add($problems, $kind, $table, $row->name, $reason);
            };

            switch ($row->type) {
                case 'c':
                    $values = $column !== null && ! isset($enums[$table][$column->attnum])
                        && ! $row->no_inherit && $row->validated && $row->enforced
                        ? $this->enumValues((string) $row->expression, $column)
                        : null;

                    if ($column !== null && $values !== null) {
                        $enums[$table][$column->attnum] = $values;
                    } else {
                        $problem('check', 'check constraints other than the one enum() writes are not supported');
                    }

                    break;
                case 'f':
                    $foreignKeys[$table][$row->name] = [
                        'deferrable' => $row->deferrable ? ($row->deferred ? 'deferred' : 'immediate') : null,
                        'notValid' => ! $row->validated,
                    ];

                    foreach ([
                        'is MATCH FULL or another match type than the default' => $row->match !== 's',
                        'sets only some columns when its target is deleted' => $row->sets_columns,
                        'is not enforced' => ! $row->enforced,
                        'covers periods' => $row->period,
                        'is the copy of a key that PostgreSQL keeps for one partition of its target' => $row->partition_clone,
                    ] as $reason => $present) {
                        if ($present) {
                            $problem('foreign', $reason);
                        }
                    }

                    break;
                case 'n':
                    // PostgreSQL 18; the column itself says NOT NULL, and the name is not preserved.
                    if ($column !== null && (! $row->validated || $row->no_inherit)) {
                        $this->add($problems, 'option', $table, "{$column->name}.not_null", 'has a NOT NULL constraint that is not validated or not inherited');
                    }

                    break;
                case 'x':
                    $problem('exclusion', 'exclusion constraints are not supported');

                    break;
                case 'p':
                case 'u':
                    // Read with their indexes, except this form, whose index is that of an exclusion constraint.
                    if ($row->period) {
                        $row->type === 'p'
                            ? $this->add($problems, 'primary', null, $table, 'is declared WITHOUT OVERLAPS')
                            : $problem('index', 'is declared WITHOUT OVERLAPS');
                    }

                    break;
                case 't':
                    // Reported as a trigger.
                    break;
                default:
                    $problem('constraint', "is a constraint of an unknown kind [{$row->type}]");
            }
        }

        return ['enums' => $enums, 'foreignKeys' => $foreignKeys];
    }

    /**
     * The values of a check that is exactly what enum() creates, as the server
     * prints it back. A check that only looks similar is not one.
     *
     * @param  ColumnRow  $column
     * @return ?list<string>
     */
    private function enumValues(string $expression, object $column): ?array
    {
        if ($column->type !== 'character varying(255)') {
            return null;
        }

        $name = preg_quote($column->quoted, '/');
        $literal = "'((?:[^']++|'')*+)'";

        if (preg_match("/^\\(\\({$name}\\)::text = {$literal}::text\\)$/", $expression, $match) === 1) {
            return [str_replace("''", "'", $match[1])];
        }

        $list = "'(?:[^']++|'')*+'::character varying";

        if (preg_match("/^\\(\\({$name}\\)::text = ANY \\(\\(ARRAY\\[({$list}(?:, {$list})*+)\\]\\)::text\\[\\]\\)\\)$/", $expression, $match) !== 1) {
            return null;
        }

        preg_match_all("/{$literal}::character varying/", $match[1], $values);

        return array_map(fn (string $value): string => str_replace("''", "'", $value), $values[1]);
    }

    /**
     * @param  array<string, array<int, ColumnRow>>  $columns
     * @param  array<string, Problem>  $problems
     * @return array<string, list<Index>>
     */
    private function readIndexes(Connection $connection, array $columns, array &$problems): array
    {
        /** @var list<IndexRow> $rows */
        $rows = $this->select($connection, self::TABLES.<<<'SQL'
            select t.relname as "table", ic.relname as name, am.amname as method,
                (select x.extname from pg_depend d join pg_extension x on x.oid = d.refobjid
                    where d.classid = 'pg_am'::regclass and d.objid = am.oid and d.deptype = 'e'
                        and d.refclassid = 'pg_extension'::regclass) as method_extension,
                i.indisunique as "unique", i.indisprimary as "primary", i.indisexclusion as exclusion,
                i.indisvalid and i.indisready and i.indislive as valid, i.indpred is not null as predicate,
                pg_get_expr(i.indexprs, i.indrelid) as expression, i.indnkeyatts as keys, i.indnatts as attributes,
                coalesce(to_jsonb(i) ->> 'indnullsnotdistinct', 'false') = 'true' as nulls_not_distinct,
                ic.reloptions is not null as options, c.condeferrable as deferrable, c.condeferred as deferred,
                a.attname as "column", y.typname,
                (select x.extname from pg_depend d join pg_extension x on x.oid = d.refobjid
                    where d.classid = 'pg_type'::regclass and d.objid = y.oid and d.deptype = 'e'
                        and d.refclassid = 'pg_extension'::regclass) as type_extension,
                o.opcname as opclass, o.opcdefault as opclass_default,
                (select x.extname from pg_depend d join pg_extension x on x.oid = d.refobjid
                    where d.classid = 'pg_opclass'::regclass and d.objid = o.oid and d.deptype = 'e'
                        and d.refclassid = 'pg_extension'::regclass) as opclass_extension,
                k.direction,
                coalesce(k.collid <> 0 and a.attnum is not null and k.collid <> a.attcollation, false) as own_collation,
                exists (select 1 from unnest(ia.attoptions) o(entry) where o.entry not like 'pg_attver=%') or coalesce(to_jsonb(ia) ->> 'attstattarget', '-1') <> '-1' as column_options
            from tables t
            join pg_index i on i.indrelid = t.oid
            join pg_class ic on ic.oid = i.indexrelid
            join pg_am am on am.oid = ic.relam
            left join pg_constraint c on c.conindid = i.indexrelid and c.conrelid = i.indrelid and c.contype in ('p', 'u', 'x')
            cross join lateral unnest(i.indkey::int2[], i.indclass::oid[], i.indcollation::oid[], i.indoption::int2[])
                with ordinality as k(attnum, opclass, collid, direction, position)
            left join pg_attribute a on a.attrelid = t.oid and a.attnum = k.attnum and k.attnum > 0
            left join pg_type y on y.oid = a.atttypid
            left join pg_opclass o on o.oid = k.opclass
            left join pg_attribute ia on ia.attrelid = i.indexrelid and ia.attnum = k.position
            order by t.relname, ic.relname, k.position
            SQL);

        $grouped = [];

        foreach ($rows as $row) {
            $table = $this->unprefixed($connection, $row->table);

            if ($table !== null) {
                $grouped[$table][$row->name][] = $row;
            }
        }

        $indexes = [];

        foreach ($grouped as $table => $ofTable) {
            $table = (string) $table;

            foreach ($ofTable as $parts) {
                // Reported as the constraint it belongs to.
                if ($parts[0]->exclusion) {
                    continue;
                }

                $reasons = [];
                $index = $this->index($parts, $columns[$table] ?? [], $reasons);

                if ($index !== null) {
                    $indexes[$table][] = $index;
                }

                foreach ($reasons as $reason) {
                    $parts[0]->primary
                        ? $this->add($problems, 'primary', null, $table, $reason)
                        : $this->add($problems, 'index', $table, $parts[0]->name, $reason);
                }
            }
        }

        return $indexes;
    }

    /**
     * @param  non-empty-list<IndexRow>  $parts  One per column of the index, in order.
     * @param  array<int, ColumnRow>  $columns  Those of the table.
     * @param  list<string>  $reasons  Why there is no builder form; filled here.
     */
    private function index(array $parts, array $columns, array &$reasons): ?Index
    {
        $first = $parts[0];
        $method = $first->method;
        $keys = array_slice($parts, 0, $first->keys);

        if (! in_array($method, self::BUILTIN_METHODS, true) && ! in_array($first->method_extension, self::LOADED_EXTENSIONS, true)) {
            $reasons[] = "uses the index method {$method}, which loading does not create";
        }

        if (! $first->valid) {
            $reasons[] = 'is not valid, for example after a failed CREATE INDEX CONCURRENTLY';
        }

        if ($first->predicate) {
            $reasons[] = 'is a partial index';
        }

        if ($first->attributes > $first->keys) {
            $reasons[] = 'has INCLUDE columns';
        }

        if ($first->options) {
            $reasons[] = 'has storage parameters';
        }

        $vector = $method === 'hnsw' && ! $first->unique && count($keys) === 1 && $first->typname === 'vector'
            && $first->opclass === 'vector_cosine_ops' && $first->opclass_extension === 'vector';
        $spatial = $method === 'gist' && ! $first->unique;

        foreach ($keys as $key) {
            $spatial = $spatial && in_array($key->typname, ['geometry', 'geography'], true) && $key->type_extension === 'postgis';

            if ($key->direction !== 0) {
                $reasons[] = 'sorts a column in another direction than the default';
            }

            if ($key->own_collation) {
                $reasons[] = 'has a collation of its own';
            }

            if ($key->column_options) {
                $reasons[] = 'has options on one of its columns';
            }

            if (! $vector && $key->opclass_default === false) {
                $reasons[] = "uses the operator class {$key->opclass}";
            } elseif (! $vector && $key->opclass_extension !== null && ! in_array($key->opclass_extension, self::LOADED_EXTENSIONS, true)) {
                $reasons[] = "needs the extension {$key->opclass_extension}, which loading does not create";
            }
        }

        $names = [];
        $language = null;
        $fulltext = false;

        if ($first->expression !== null) {
            $search = $first->keys === 1 && ! $first->unique ? $this->fullText($first->expression, $columns) : null;

            if ($search === null) {
                $reasons[] = 'indexes an expression';
            } elseif ($method !== 'gin') {
                $reasons[] = 'is a full-text index that is not GIN, and Laravel creates no other kind';
            } else {
                $fulltext = true;
                [$language, $names] = $search;
            }
        } else {
            foreach ($keys as $key) {
                $names[] = (string) $key->column;
            }
        }

        if ($reasons !== []) {
            return null;
        }

        $kind = match (true) {
            $first->primary => 'primary',
            $first->unique => 'unique',
            $fulltext => 'fulltext',
            $spatial => 'spatial',
            $vector => 'vector',
            default => 'index',
        };

        return new Index(
            name: $first->primary ? 'primary' : $first->name,
            columns: $names,
            kind: $kind,
            algorithm: $kind === 'index' && $method !== 'btree' ? $method : null,
            language: $language === 'english' ? null : $language,
            nullsNotDistinct: $first->nulls_not_distinct,
            deferrable: $first->deferrable === true ? ($first->deferred === true ? 'deferred' : 'immediate') : null,
        );
    }

    /**
     * The language and columns of an expression, if it is exactly what
     * fullText() indexes.
     *
     * @param  array<int, ColumnRow>  $columns
     * @return ?array{string, list<string>}
     */
    private function fullText(string $expression, array $columns): ?array
    {
        $identifier = '"(?:[^"]++|"")++"|[a-z_][a-z0-9_]*+';
        preg_match_all("/to_tsvector\\('([A-Za-z0-9_]+)'::regconfig, (\\((?:{$identifier})\\)::text|{$identifier})\\)/", $expression, $matches, PREG_SET_ORDER);

        $byName = array_column($columns, null, 'quoted');
        $names = [];
        $languages = [];
        $rebuilt = '';

        foreach ($matches as $match) {
            $cast = str_ends_with($match[2], '::text');
            $column = $byName[$cast ? substr($match[2], 1, -7) : $match[2]] ?? null;

            // The server casts varchar and char to text, and nothing else.
            if ($column === null || $cast !== in_array($column->typname, ['varchar', 'bpchar'], true)) {
                return null;
            }

            $names[] = $column->name;
            $languages[] = $match[1];
            $rebuilt = $rebuilt === '' ? $match[0] : "({$rebuilt} || {$match[0]})";
        }

        if ($rebuilt !== $expression || count(array_unique($languages)) !== 1) {
            return null;
        }

        return [$languages[0], $names];
    }

    /**
     * @param  array<string, Problem>  $problems
     */
    private function tableProblems(Connection $connection, array &$problems): void
    {
        /** @var list<object{table: string, partitioned: bool, partition: bool, persistence: string, options: bool, method: ?string, typed: bool, identity: string, security: bool, forced: bool, disabled_triggers: bool, clustered: bool}> $rows */
        $rows = $this->select($connection, self::TABLES.<<<'SQL'
            select t.relname as "table", c.relkind = 'p' as partitioned, c.relispartition as partition,
                c.relpersistence as persistence, c.reloptions is not null or toast.reloptions is not null as options,
                am.amname as method, c.reloftype <> 0 as typed, c.relreplident as identity,
                c.relrowsecurity as security, c.relforcerowsecurity as forced,
                exists (select 1 from pg_trigger g where g.tgrelid = c.oid and g.tgisinternal and g.tgenabled <> 'O') as disabled_triggers,
                exists (select 1 from pg_index i where i.indrelid = c.oid and i.indisclustered) as clustered
            from tables t
            join pg_class c on c.oid = t.oid
            left join pg_class toast on toast.oid = c.reltoastrelid
            left join pg_am am on am.oid = c.relam
            order by t.relname
            SQL);

        foreach ($rows as $row) {
            $table = $this->unprefixed($connection, $row->table);

            if ($table === null) {
                continue;
            }

            if ($row->partitioned) {
                $this->add($problems, 'partition', null, $table, 'is partitioned');
            }

            if ($row->partition) {
                $this->add($problems, 'partition', null, $table, 'is a partition of another table');
            }

            foreach ([
                'persistence' => [$row->persistence !== 'p', 'is unlogged or otherwise not permanent'],
                'storage' => [$row->options, 'has storage parameters'],
                'access_method' => [$row->method !== null && $row->method !== 'heap', "uses the access method {$row->method}"],
                'of_type' => [$row->typed, 'is a typed table'],
                'replica_identity' => [$row->identity !== 'd', 'has a replica identity of its own'],
                'row_level_security' => [$row->security || $row->forced, 'has row-level security'],
                'disabled_triggers' => [$row->disabled_triggers, 'has foreign key or constraint triggers disabled'],
                'cluster' => [$row->clustered, 'is marked to be clustered on an index'],
            ] as $name => [$present, $reason]) {
                if ($present) {
                    $this->add($problems, 'option', $table, $name, $reason);
                }
            }
        }

        /** @var list<object{table: string, parent: string}> $children */
        $children = $this->select($connection, self::TABLES.<<<'SQL'
            select t.relname as "table", p.relname as parent
            from tables t
            join pg_inherits i on i.inhrelid = t.oid
            join pg_class p on p.oid = i.inhparent
            where not t.relispartition
            order by t.relname, i.inhseqno
            SQL);

        foreach ($children as $child) {
            $table = $this->unprefixed($connection, $child->table);

            if ($table !== null) {
                $this->add($problems, 'option', $table, 'inherits', "inherits from {$child->parent}");
            }
        }
    }

    /**
     * Whatever hangs on a table without being part of its definition.
     *
     * @param  array<string, Problem>  $problems
     */
    private function attachmentProblems(Connection $connection, array &$problems): void
    {
        /** @var list<object{kind: string, table: string, name: string}> $rows */
        $rows = $this->select($connection, self::TABLES.<<<'SQL'
            select 'trigger' as kind, t.relname as "table", g.tgname::text as name
            from tables t join pg_trigger g on g.tgrelid = t.oid
            where not g.tgisinternal
                and not exists (select 1 from pg_depend e where e.classid = 'pg_trigger'::regclass and e.objid = g.oid and e.deptype = 'e')
            union all
            select 'rule', t.relname, r.rulename::text from tables t join pg_rewrite r on r.ev_class = t.oid
            union all
            select 'policy', t.relname, p.polname::text from tables t join pg_policy p on p.polrelid = t.oid
            union all
            select 'statistics', t.relname, s.stxname::text from tables t join pg_statistic_ext s on s.stxrelid = t.oid
            union all
            select 'publication', t.relname, p.pubname::text
            from tables t join pg_publication_rel r on r.prrelid = t.oid join pg_publication p on p.oid = r.prpubid
            union all
            select 'security_label', t.relname, l.provider
            from tables t join pg_seclabel l on l.classoid = 'pg_class'::regclass and l.objoid = t.oid
            order by 1, 2, 3
            SQL);

        $reasons = [
            'trigger' => 'triggers are not supported',
            'rule' => 'rules are not supported',
            'policy' => 'row-level security policies are not supported',
            'statistics' => 'extended statistics are not supported',
            'publication' => 'is published by a publication',
        ];

        foreach ($rows as $row) {
            $table = $this->unprefixed($connection, $row->table);

            if ($table === null) {
                continue;
            }

            if ($row->kind === 'security_label') {
                $this->add($problems, 'option', $table, 'security_label', 'has a security label');
            } else {
                $this->add($problems, $row->kind, $table, $row->name, $reasons[$row->kind]);
            }
        }
    }

    /**
     * Objects of the current schema that are not tables or parts of one.
     *
     * @return list<Problem>
     */
    private function objectProblems(Connection $connection): array
    {
        /** @var object{version: int} $server */
        $server = $this->select($connection, "select current_setting('server_version_num')::int as version")[0];

        $schema = '(select oid from pg_namespace where nspname = current_schema())';
        $ownedBy = fn (string $catalog, string $oid, string $type = 'e'): string => "exists (select 1 from pg_depend e where e.classid = '{$catalog}'::regclass and e.objid = {$oid} and e.deptype = '{$type}')";
        $plain = fn (string $kind, string $catalog, string $name, string $namespace): string => "select '{$kind}' as kind, o.{$name}::text as name, '' as signature from {$catalog} o "
            ."where o.{$namespace} = {$schema} and not {$ownedBy($catalog, 'o.oid')}";

        $queries = [
            "select case c.relkind when 'v' then 'view' when 'm' then 'materialized_view' when 'f' then 'foreign_table' else 'relation' end as kind, "
                ."c.relname::text as name, '' as signature from pg_class c where c.relnamespace = {$schema} "
                ."and c.relkind not in ('r', 'p', 'i', 'I', 'S', 'c') and not {$ownedBy('pg_class', 'c.oid')}",
            // Not the array, row and multirange types that come with another object.
            "select case y.typtype when 'e' then 'enum' when 'd' then 'domain' when 'c' then 'composite' when 'r' then 'range' else 'type' end, "
                ."y.typname::text, '' from pg_type y where y.typnamespace = {$schema} "
                .'and not exists (select 1 from pg_type e where e.typarray = y.oid) '
                ."and not (y.typtype = 'c' and exists (select 1 from pg_class c where c.oid = y.typrelid and c.relkind <> 'c')) "
                .'and not exists (select 1 from pg_range r where r.rngmultitypid = y.oid) '
                ."and not {$ownedBy('pg_type', 'y.oid')}",
            // Not the constructors of range types.
            "select case p.prokind when 'f' then 'function' when 'p' then 'procedure' when 'a' then 'aggregate' when 'w' then 'window' else 'routine' end, "
                .'p.proname::text, pg_get_function_identity_arguments(p.oid) from pg_proc p '
                ."where p.pronamespace = {$schema} and not {$ownedBy('pg_proc', 'p.oid')} and not {$ownedBy('pg_proc', 'p.oid', 'i')}",
            "select 'operator', o.oprname::text, format_type(o.oprleft, null) || ',' || format_type(o.oprright, null) from pg_operator o "
                ."where o.oprnamespace = {$schema} and not {$ownedBy('pg_operator', 'o.oid')}",
            $plain('opclass', 'pg_opclass', 'opcname', 'opcnamespace'),
            $plain('opfamily', 'pg_opfamily', 'opfname', 'opfnamespace').' and not exists (select 1 from pg_opclass c where c.opcfamily = o.oid)',
            $plain('collation', 'pg_collation', 'collname', 'collnamespace'),
            $plain('conversion', 'pg_conversion', 'conname', 'connamespace'),
            $plain('tsconfig', 'pg_ts_config', 'cfgname', 'cfgnamespace'),
            $plain('tsdictionary', 'pg_ts_dict', 'dictname', 'dictnamespace'),
            $plain('tsparser', 'pg_ts_parser', 'prsname', 'prsnamespace'),
            $plain('tstemplate', 'pg_ts_template', 'tmplname', 'tmplnamespace'),
            // Those of tables that are read are reported with their table.
            $plain('statistics', 'pg_statistic_ext', 'stxname', 'stxnamespace')
                ." and not exists (select 1 from pg_class c where c.oid = o.stxrelid and c.relnamespace = {$schema} and c.relkind in ('r', 'p'))",
        ];

        if ($server->version >= 150000) {
            $queries[] = "select 'publication', p.pubname::text, '' from pg_publication_namespace s "
                ."join pg_publication p on p.oid = s.pnpubid where s.pnnspid = {$schema}";
        }

        /** @var list<object{kind: string, name: string, signature: string}> $rows */
        $rows = $this->select($connection, implode(' union all ', $queries).' order by 1, 2, 3');

        $problems = [];
        $seen = [];

        foreach ($rows as $row) {
            [$kind, $reason] = self::OBJECTS[$row->kind];
            $name = $row->kind === 'foreign_table' ? $this->unprefixed($connection, $row->name) : $row->name;

            if ($name === null) {
                continue;
            }

            $count = $seen["{$kind}:{$name}"] = ($seen["{$kind}:{$name}"] ?? 0) + 1;
            $problems[] = new Problem($kind, null, $count > 1 ? "{$name}#{$count}" : $name, $reason);
        }

        return $problems;
    }

    /**
     * One problem per key, however many things are wrong with it.
     *
     * @param  array<string, Problem>  $problems
     */
    private function add(array &$problems, string $kind, ?string $table, string $name, string $reason): void
    {
        $key = (new Problem($kind, $table, $name, $reason))->key();
        $earlier = isset($problems[$key]) ? explode('; ', $problems[$key]->reason) : [];

        $problems[$key] = new Problem($kind, $table, $name, implode('; ', array_unique([...$earlier, $reason])));
    }

    /**
     * The name without the connection's prefix, or null for a table without it.
     */
    private function unprefixed(Connection $connection, string $table): ?string
    {
        $prefix = $connection->getTablePrefix();

        return str_starts_with($table, $prefix) ? substr($table, strlen($prefix)) : null;
    }

    /**
     * Under the settings that pg_dump pins too: pg_get_expr() and
     * format_type() write things the way the session is set.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    private function reading(Connection $connection, Closure $read): mixed
    {
        return SessionSettings::reading($connection, function () use ($connection, $read): mixed {
            // Without a current schema every query would quietly find nothing.
            if ($this->select($connection, 'select current_schema() as name where current_schema() is not null') === []) {
                throw new RuntimeException('PostgreSQL has no current schema; check the search_path of the connection.');
            }

            return $read();
        });
    }

    /**
     * Rows travel as JSON, which keeps numbers and booleans whatever the
     * connection's PDO options say. A query is sent once.
     *
     * @return list<mixed>
     */
    private function select(Connection $connection, string $sql): array
    {
        $read = $this->read[$connection] ?? [];

        if (! isset($read[$sql])) {
            /** @var list<object{result: string}> $rows */
            $rows = $connection->selectFromWriteConnection("select to_jsonb(q)::text as result from ({$sql}) q");
            $read[$sql] = array_map(fn (object $row): mixed => json_decode($row->result, flags: JSON_THROW_ON_ERROR), $rows);
            $this->read[$connection] = $read;
        }

        return $read[$sql];
    }
}
