<?php

declare(strict_types=1);

namespace Phema\Read;

use Illuminate\Database\Connection;
use Phema\Model\Index;
use Phema\Model\Problem;
use Phema\ServerNames;
use Phema\SessionSettings;
use RuntimeException;
use WeakMap;

/**
 * Reads the SQL Server catalog for one schema, the user's schema_name().
 *
 * Every query covers all tables at once. Whole catalog rows are fetched and read
 * by name, so that one statement serves 2017 to 2025, and so that a flag of a
 * newer server that Phema does not know is reported when it is set.
 *
 * SQL Server answers a user who may not see something with less, not with an
 * error, so nothing is read before assertAllIsVisible().
 *
 * @phpstan-type Row array<string, ?string>
 */
final class SqlServerInspector implements Inspector
{
    /** Laravel creates only the Unicode types. */
    private const array REFUSED_TYPES = [
        'varchar' => 'is varchar, and the schema builder creates only nvarchar',
        'char' => 'is char, and the schema builder creates only nchar',
    ];

    /** Types whose values depend on the ANSI_PADDING they were created with; the Unicode ones are always padded. */
    private const array PADDED_TYPES = ['binary', 'varbinary', 'char', 'varchar'];

    private const array NUMBER_TYPES = ['bigint', 'int', 'smallint', 'tinyint', 'bit', 'decimal', 'numeric', 'float', 'real'];

    /** Types with methods, which an expression calls as "[column].[method]()". */
    private const array METHOD_TYPES = ['geometry', 'geography', 'hierarchyid'];

    /*
     * Every column of sys.tables, sys.columns and sys.indexes from 2017 to 2025:
     * the value it has on what Laravel creates and why any other is a problem,
     * or null for one that the model carries, that is judged on its own or that
     * says nothing the file should keep (ids, dates, filegroups, owners).
     *
     * A column that is not listed, of a newer server, is a problem where it holds
     * anything but NULL, 0 or ''. A new column that is on by default thus stops
     * the dump until Phema knows it or "ignore" lists it, and is only missed
     * where every object has it off.
     */
    private const array TABLE_COLUMNS = [
        'name' => null,
        'object_id' => null,
        'principal_id' => null,
        'schema_id' => null,
        'parent_object_id' => null,
        'type' => null,
        'type_desc' => null,
        'create_date' => null,
        'modify_date' => null,
        'is_ms_shipped' => null,
        'is_published' => ['0', 'is published for replication'],
        'is_schema_published' => ['0', 'has its schema published for replication'],
        'lob_data_space_id' => null,
        'filestream_data_space_id' => null,
        'max_column_id_used' => null,
        'lock_on_bulk_load' => ['0', 'is locked as a whole by a bulk load'],
        'uses_ansi_nulls' => ['1', 'was created with ANSI_NULLS off'],
        'is_replicated' => ['0', 'is replicated'],
        'has_replication_filter' => ['0', 'has a replication filter'],
        'is_merge_published' => ['0', 'is published for merge replication'],
        'is_sync_tran_subscribed' => ['0', 'subscribes to transactional replication'],
        'has_unchecked_assembly_data' => ['0', 'holds assembly data that was not checked'],
        'text_in_row_limit' => ['0', 'keeps large text in the row'],
        'large_value_types_out_of_row' => ['0', 'keeps large values out of the row'],
        'is_tracked_by_cdc' => ['0', 'is tracked by change data capture'],
        'lock_escalation' => ['0', 'has a lock escalation of its own'],
        'lock_escalation_desc' => null,
        'is_filetable' => ['0', 'is a file table'],
        'is_memory_optimized' => ['0', 'is memory-optimized'],
        'durability' => null,
        'durability_desc' => null,
        'temporal_type' => null,
        'temporal_type_desc' => null,
        'history_table_id' => null,
        'is_remote_data_archive_enabled' => ['0', 'is stretched to a remote server'],
        'is_external' => ['0', 'is an external table'],
        'history_retention_period' => null,
        'history_retention_period_unit' => null,
        'history_retention_period_unit_desc' => null,
        'is_node' => ['0', 'is a graph node table'],
        'is_edge' => ['0', 'is a graph edge table'],
        'data_retention_period' => ['-1', 'deletes old data'],
        'data_retention_period_unit' => null,
        'data_retention_period_unit_desc' => null,
        'ledger_type' => ['0', 'is a ledger table'],
        'ledger_type_desc' => null,
        'ledger_view_id' => null,
        'is_dropped_ledger_table' => ['0', 'is a dropped ledger table'],
    ];

    /** Those of TABLE_COLUMNS that make it another kind of table, and not a setting of one. */
    private const array TABLE_KINDS = ['is_filetable', 'is_memory_optimized', 'is_external', 'is_node', 'is_edge', 'ledger_type'];

    private const array COLUMN_COLUMNS = [
        'object_id' => null,
        'name' => null,
        'column_id' => null,
        'system_type_id' => null,
        'user_type_id' => null,
        'max_length' => null,
        'precision' => null,
        'scale' => null,
        'collation_name' => null,
        'is_nullable' => null,
        'is_ansi_padded' => null,
        'is_rowguidcol' => ['0', 'is a ROWGUIDCOL column'],
        'is_identity' => null,
        'is_computed' => null,
        'is_filestream' => ['0', 'is stored as FILESTREAM'],
        'is_replicated' => ['0', 'is replicated'],
        'is_non_sql_subscribed' => ['0', 'has a subscriber that is not SQL Server'],
        'is_merge_published' => ['0', 'is published for merge replication'],
        'is_dts_replicated' => ['0', 'is replicated by Integration Services'],
        'is_xml_document' => ['0', 'holds XML documents'],
        'xml_collection_id' => ['0', 'is typed by an XML schema collection'],
        'default_object_id' => null,
        'rule_object_id' => ['0', 'has a bound rule'],
        'is_sparse' => ['0', 'is sparse'],
        'is_column_set' => ['0', 'is a column set'],
        'generated_always_type' => ['0', 'is generated always by the server'],
        'generated_always_type_desc' => null,
        'encryption_type' => [null, 'is encrypted'],
        'encryption_type_desc' => null,
        'encryption_algorithm_name' => null,
        'column_encryption_key_id' => null,
        'column_encryption_key_database_name' => null,
        'is_hidden' => ['0', 'is hidden'],
        'is_masked' => ['0', 'is masked'],
        'graph_type' => [null, 'is a column of a graph table'],
        'graph_type_desc' => null,
        'is_data_deletion_filter_column' => ['0', 'filters the deletion of old data'],
        'ledger_view_column_type' => [null, 'is a column of a ledger view'],
        'ledger_view_column_type_desc' => null,
        'is_dropped_ledger_column' => ['0', 'is a dropped ledger column'],
        // Those of the vector type, which is a type the builder has no call for on SQL Server.
        'vector_dimensions' => null,
        'vector_base_type' => null,
        'vector_base_type_desc' => null,
    ];

    private const array INDEX_COLUMNS = [
        'object_id' => null,
        'name' => null,
        'index_id' => null,
        'type' => null,
        'type_desc' => null,
        'is_unique' => null,
        'data_space_id' => null,
        'ignore_dup_key' => ['0', 'ignores duplicate keys'],
        'is_primary_key' => null,
        'is_unique_constraint' => null,
        'fill_factor' => ['0', 'has a fill factor'],
        'is_padded' => ['0', 'pads its intermediate pages'],
        'is_disabled' => ['0', 'is disabled'],
        'is_hypothetical' => ['0', 'is hypothetical'],
        'is_ignored_in_optimization' => ['0', 'is ignored by the optimizer'],
        'allow_row_locks' => ['1', 'has row locks off'],
        'allow_page_locks' => ['1', 'has page locks off'],
        'has_filter' => ['0', 'has a filter'],
        'filter_definition' => null,
        'compression_delay' => [null, 'delays its compression'],
        'suppress_dup_key_messages' => ['0', 'suppresses messages about duplicate keys'],
        'auto_created' => ['0', 'was created by automatic tuning'],
        'optimize_for_sequential_key' => ['0', 'is optimized for sequential keys'],
    ];

    /** sys.indexes.type of the kinds the builder cannot create. Any other unknown number is one too. */
    private const array INDEX_TYPES = [
        3 => 'is an XML index',
        5 => 'is a clustered columnstore index',
        6 => 'is a columnstore index',
        7 => 'is a hash index',
        9 => 'is a JSON index',
    ];

    /** sys.objects.type of what stands on its own in a schema, and of triggers. */
    private const array OBJECTS = [
        'V' => ['view', 'views are not supported'],
        'P' => ['procedure', 'procedures are not supported'],
        'PC' => ['procedure', 'CLR procedures are not supported'],
        'X' => ['procedure', 'extended procedures are not supported'],
        'RF' => ['procedure', 'replication filter procedures are not supported'],
        'FN' => ['function', 'functions are not supported'],
        'IF' => ['function', 'table functions are not supported'],
        'TF' => ['function', 'table functions are not supported'],
        'FS' => ['function', 'CLR functions are not supported'],
        'FT' => ['function', 'CLR table functions are not supported'],
        'AF' => ['function', 'aggregate functions are not supported'],
        'SO' => ['sequence', 'sequences are not supported'],
        'SN' => ['synonym', 'synonyms are not supported'],
        'R' => ['rule', 'rules are not supported'],
        'D' => ['default', 'default objects are not supported'],
        'SQ' => ['queue', 'queues are not supported'],
        'SP' => ['policy', 'security policies are not supported'],
        'TR' => ['trigger', 'triggers are not supported'],
        'TA' => ['trigger', 'CLR triggers are not supported'],
    ];

    /** The property Management Studio puts on what it adds for its diagrams. */
    private const string TOOL = "exists (select 1 from sys.extended_properties p where p.class = 1 and p.minor_id = 0
        and p.major_id = %s and p.name = 'microsoft_database_tools_support')";

    /** @var WeakMap<Connection, array<string, list<Row>>> By query. */
    private WeakMap $read;

    /** @var WeakMap<Connection, ServerNames> */
    private WeakMap $names;

    public function __construct(?ServerNames $names = null)
    {
        $this->read = new WeakMap;
        $this->names = new WeakMap;

        if ($names !== null) {
            $this->names[$names->connection] = $names;
        }
    }

    public function indexes(Connection $connection): array
    {
        return $this->reading($connection, function () use ($connection): array {
            $problems = [];

            return $this->readIndexes($connection, $problems);
        });
    }

    public function columnFacts(Connection $connection): array
    {
        return $this->reading($connection, function () use ($connection): array {
            $problems = [];

            return $this->readColumns($connection, $problems);
        });
    }

    /**
     * Laravel reports the actions as they are.
     */
    public function foreignKeyFacts(Connection $connection): array
    {
        return [];
    }

    /**
     * SQL Server tables have no engine or collation, and comments are problems.
     */
    public function tableFacts(Connection $connection): array
    {
        return [];
    }

    public function problems(Connection $connection): array
    {
        return $this->reading($connection, function () use ($connection): array {
            $problems = [];

            $this->tableProblems($connection, $problems);
            $this->readColumns($connection, $problems);
            $this->readIndexes($connection, $problems);
            $this->foreignKeyProblems($connection, $problems);
            $this->statisticsProblems($connection, $problems);
            $this->classificationProblems($connection, $problems);
            $this->policyProblems($connection, $problems);
            $this->propertyProblems($connection, $problems);
            $this->objectProblems($connection, $problems);

            return array_values($problems);
        });
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $read
     * @return T
     */
    private function reading(Connection $connection, \Closure $read): mixed
    {
        return SessionSettings::reading($connection, function () use ($connection, $read): mixed {
            $this->assertAllIsVisible($connection);

            return $read();
        });
    }

    /**
     * Stops for a user who may be shown less than there is. Wanted is membership
     * in db_owner, or the effective VIEW DEFINITION permission with no denial that
     * applies to the user: a denial on an object or a schema hides it without a
     * word. db_ddladmin is not enough, as a denial at server level, which the
     * user cannot see, hides every table from it.
     */
    private function assertAllIsVisible(Connection $connection): void
    {
        $user = $this->select($connection, "select is_member('db_owner') as owner,
            has_perms_by_name(db_name(), 'DATABASE', 'VIEW DEFINITION') as viewer, user_name() as name")[0];

        // A permission of its own, which VIEW DEFINITION does not bring; servers before 2019
        // know neither the permission nor the classifications, and answer NULL.
        if ($this->select($connection, "select has_perms_by_name(db_name(), 'DATABASE', 'VIEW ANY SENSITIVITY CLASSIFICATION') as viewer")[0]['viewer'] === '0') {
            throw $this->hidden((string) $user['name']);
        }

        if ($user['owner'] === '1') {
            return;
        }

        // Of every class: objects, schemas, types, assemblies, XML schema collections. is_member()
        // is 1 for the user, "public" and every role the user is in, nested ones too.
        if ($user['viewer'] !== '1' || $this->select($connection, "select top (1) 1 as denied from sys.database_permissions p
            where p.state = 'D' and p.permission_name in ('VIEW DEFINITION', 'CONTROL')
                and is_member(user_name(p.grantee_principal_id)) = 1") !== []) {
            throw $this->hidden((string) $user['name']);
        }
    }

    private function hidden(string $user): RuntimeException
    {
        $user = '['.str_replace(']', ']]', $user).']';

        return new RuntimeException("The user {$user} may not see the whole database, so a dump could lose parts of it "
            ."without a word. Dump as a member of db_owner, or run \"GRANT VIEW DEFINITION TO {$user}\" (from SQL Server 2019 "
            .'also VIEW ANY SENSITIVITY CLASSIFICATION, and SELECT on the migrations table), and take back any DENY of '
            .'these or of CONTROL that applies to the user.');
    }

    /**
     * The tables of the current schema, by object_id. "name" is without the
     * prefix, null for a table that does not carry it. "read" is the name of a
     * table that is read: not one that Laravel does not list.
     *
     * @return array<string, array{row: Row, name: ?string, read: ?string}>
     */
    private function tables(Connection $connection): array
    {
        $rows = $this->select($connection, 'select t.*, case when t.name = \'sysdiagrams\' then 1 else 0 end as phema_diagrams,
                case when '.sprintf(self::TOOL, 't.object_id').' then 1 else 0 end as phema_tool
            from sys.tables t where t.schema_id = schema_id() and t.is_ms_shipped = 0 order by t.name');
        $names = $this->names($connection);
        $tables = [];

        foreach ($rows as $row) {
            $name = $names->unprefixed((string) $row['name'], $connection->getTablePrefix());
            $listed = $row['phema_diagrams'] !== '1' && $row['is_external'] !== '1';
            $tables[(string) $row['object_id']] = ['row' => $row, 'name' => $name, 'read' => $listed ? $name : null];
        }

        return $tables;
    }

    private function names(Connection $connection): ServerNames
    {
        return $this->names[$connection] ??= new ServerNames($connection);
    }

    /**
     * @param  array<string, Problem>  $problems
     */
    private function tableProblems(Connection $connection, array &$problems): void
    {
        $tables = $this->tables($connection);

        foreach ($tables as ['row' => $row, 'name' => $name]) {
            if ($name === null) {
                continue;
            }

            // Management Studio's own is left out; another of that name Laravel does not list.
            if ($row['phema_diagrams'] === '1') {
                if ($row['phema_tool'] !== '1') {
                    $this->add($problems, 'table', null, $name, 'has the name of the diagram table of Management Studio, which Laravel leaves out');
                }

                continue;
            }

            foreach ($this->departures($row, self::TABLE_COLUMNS) as $column => $reason) {
                if (in_array($column, self::TABLE_KINDS, true)) {
                    $this->add($problems, 'table', null, $name, $reason);
                } else {
                    $this->add($problems, 'option', $name, $this->attribute($column), $reason);
                }
            }

            $temporal = $row['temporal_type'];

            if ($temporal !== '0') {
                $this->add($problems, 'table', null, $name, $temporal === '1' ? 'is the history table of a temporal table' : 'is a temporal table');
            }
        }

        $kinds = [
            'change_tracking' => 'has change tracking',
            'fulltext' => 'has a full-text index, which the schema builder cannot create',
        ];

        foreach ($this->select($connection, "select object_id, 'change_tracking' as kind from sys.change_tracking_tables
                union all select object_id, 'fulltext' from sys.fulltext_indexes") as $row) {
            $table = $tables[(string) $row['object_id']]['read'] ?? null;

            if ($table !== null) {
                $this->add($problems, 'option', $table, (string) $row['kind'], $kinds[(string) $row['kind']]);
            }
        }
    }

    /**
     * Labels that "ADD SENSITIVITY CLASSIFICATION" puts on columns, which servers
     * before 2019 do not have.
     *
     * @param  array<string, Problem>  $problems
     */
    private function classificationProblems(Connection $connection, array &$problems): void
    {
        if ($this->select($connection, "select 1 as present where object_id('sys.sensitivity_classifications') is not null") === []) {
            return;
        }

        $tables = $this->tables($connection);

        foreach ($this->select($connection, 'select s.major_id as object_id, c.name
                from sys.sensitivity_classifications s
                join sys.columns c on c.object_id = s.major_id and c.column_id = s.minor_id
                order by c.name') as $row) {
            $table = $tables[(string) $row['object_id']]['read'] ?? null;

            if ($table !== null) {
                $this->add($problems, 'option', $table, "{$row['name']}.sensitivity", 'has a sensitivity classification');
            }
        }
    }

    /**
     * A policy of another schema can filter the rows of these tables; one of this
     * schema is reported with its other objects.
     *
     * @param  array<string, Problem>  $problems
     */
    private function policyProblems(Connection $connection, array &$problems): void
    {
        $tables = $this->tables($connection);

        foreach ($this->select($connection, 'select s.target_object_id as object_id, schema_name(p.schema_id) as phema_schema, p.name
                from sys.security_predicates s
                join sys.security_policies p on p.object_id = s.object_id
                where p.schema_id <> schema_id()
                order by p.name') as $row) {
            $table = $tables[(string) $row['object_id']]['read'] ?? null;

            if ($table !== null) {
                $this->add($problems, 'policy', $table, "{$row['phema_schema']}.{$row['name']}", 'a security policy filters its rows');
            }
        }
    }

    /**
     * @return array<string, list<Row>> By table name, in the order of the columns.
     */
    private function columns(Connection $connection): array
    {
        $rows = $this->select($connection, 'select c.*, y.name as phema_type, schema_name(y.schema_id) as phema_type_schema,
                y.is_user_defined as phema_alias, o.parent_object_id as phema_default_parent, d.definition as phema_default,
                m.definition as phema_computed, m.is_persisted as phema_persisted,
                cast(i.seed_value as nvarchar(40)) as phema_seed, cast(i.increment_value as nvarchar(40)) as phema_step,
                i.is_not_for_replication as phema_identity_not_for_replication,
                cast(databasepropertyex(db_name(), \'Collation\') as nvarchar(128)) as phema_database_collation
            from sys.columns c
            join sys.tables t on t.object_id = c.object_id and t.schema_id = schema_id()
            left join sys.types y on y.user_type_id = c.user_type_id
            left join sys.objects o on o.object_id = c.default_object_id
            left join sys.default_constraints d on d.object_id = c.default_object_id and d.parent_object_id = c.object_id
            left join sys.computed_columns m on m.object_id = c.object_id and m.column_id = c.column_id
            left join sys.identity_columns i on i.object_id = c.object_id and i.column_id = c.column_id
            order by c.object_id, c.column_id');
        $tables = $this->tables($connection);
        $columns = [];

        foreach ($rows as $row) {
            $table = $tables[(string) $row['object_id']]['read'] ?? null;

            if ($table !== null) {
                $columns[$table][] = $row;
            }
        }

        return $columns;
    }

    /**
     * @param  array<string, Problem>  $problems
     * @return array<string, array<string, array{default: ?string, defaultIsExpression: bool, autoIncrement: bool, generated: ?string, stored: bool, collation: ?string, enum?: list<string>}>>
     */
    private function readColumns(Connection $connection, array &$problems): array
    {
        $enums = $this->enums($connection, $problems);
        $declared = $this->declaredNotNull($connection);
        $schemas = array_map(fn (array $row): string => mb_strtolower((string) $row['name']), $this->select($connection, 'select name from sys.schemas'));
        $facts = [];

        foreach ($this->columns($connection) as $table => $columns) {
            $table = (string) $table;

            $methodColumns = [];

            foreach ($columns as $column) {
                $called = (string) $column['name'];

                // "[dbo].[f]" stays a function where a column is called "dbo".
                if (in_array($column['phema_type'], self::METHOD_TYPES, true) && ! in_array(mb_strtolower($called), $schemas, true)) {
                    $methodColumns[] = $called;
                }
            }

            foreach ($columns as $column) {
                $name = (string) $column['name'];
                $type = $column['phema_type'] ?? throw $this->hidden($this->user($connection));
                $computed = $column['is_computed'] === '1';
                $bound = $column['default_object_id'] !== '0' && $column['phema_default_parent'] === '0';
                $problem = function (string $reason) use (&$problems, $table, $name): void {
                    $this->add($problems, 'column', $table, $name, $reason);
                };
                $option = function (string $attribute, string $reason) use (&$problems, $table, $name): void {
                    $this->add($problems, 'option', $table, "{$name}.{$attribute}", $reason);
                };

                if ($column['phema_alias'] === '1') {
                    $problem("uses the type {$column['phema_type_schema']}.{$type}, which loading does not create");
                } elseif (isset(self::REFUSED_TYPES[$type])) {
                    $problem(self::REFUSED_TYPES[$type]);
                }

                // The server's own columns of a graph table, which is reported as a whole.
                foreach (($column['graph_type'] ?? null) !== null ? [] : $this->departures($column, self::COLUMN_COLUMNS) as $attribute => $reason) {
                    $option($this->attribute($attribute), $reason);
                }

                foreach ([
                    'default' => [$bound, 'has a bound default object'],
                    'ansi_padding' => [$column['is_ansi_padded'] === '0' && in_array($type, self::PADDED_TYPES, true), 'was created with ANSI_PADDING off'],
                    'identity' => [$column['is_identity'] === '1' && [$column['phema_seed'], $column['phema_step']] !== ['1', '1'], 'counts from another start or by another step than 1'],
                    'identity_type' => [$column['is_identity'] === '1' && in_array($type, ['decimal', 'numeric'], true), 'counts on a decimal, which the schema builder cannot express'],
                    'identity_replication' => [$column['phema_identity_not_for_replication'] === '1', 'has an identity that is not for replication'],
                ] as $attribute => [$present, $reason]) {
                    if ($present) {
                        $option($attribute, $reason);
                    }
                }

                [$default, $isExpression, $generated] = [null, false, null];

                if ($column['default_object_id'] !== '0' && ! $bound) {
                    $definition = $column['phema_default'] ?? throw $this->hidden($this->user($connection));
                    [$default, $isExpression] = $this->defaultValue($definition, $type);

                    if ($isExpression && $this->usesAnObject($definition)) {
                        $problem('takes its default from a function or a sequence, which loading does not create');
                    }
                }

                if ($computed) {
                    $generated = $column['phema_computed'] ?? throw $this->hidden($this->user($connection));

                    if ($this->usesAnObject($generated, $methodColumns)) {
                        $problem('is computed by a function, which loading does not create');
                    }

                    if (isset($declared[$table][$name])) {
                        $problem('is a persisted NOT NULL column, which the schema builder cannot write, and the server does not say that '
                            .'its expression implies it (a user without SELECT cannot ask)');
                    }
                }

                $facts[$table][$name] = [
                    'default' => $default,
                    'defaultIsExpression' => $isExpression,
                    'autoIncrement' => $column['is_identity'] === '1',
                    'generated' => $generated,
                    'stored' => $column['phema_persisted'] === '1',
                    // A computed column takes its collation from its expression.
                    'collation' => $computed || $column['collation_name'] === $column['phema_database_collation'] ? null : $column['collation_name'],
                    ...(isset($enums[$table][$name]) ? ['enum' => $enums[$table][$name]] : []),
                ];
            }
        }

        return $facts;
    }

    /**
     * A literal is the value itself; anything else stays the server's SQL, which
     * reloads to the same text. A number is a literal only on a numeric column.
     *
     * @return array{?string, bool} The default and whether it is an expression.
     */
    private function defaultValue(string $definition, string $type): array
    {
        if ($definition === '(NULL)') {
            return [null, false];
        }

        if (preg_match("/^\\(N?'((?:[^']++|'')*+)'\\)$/", $definition, $match) === 1) {
            return [str_replace("''", "'", $match[1]), false];
        }

        if (in_array($type, self::NUMBER_TYPES, true) && preg_match('/^\(\((-?[0-9]+(\.[0-9]*)?)\)\)$/', $definition, $match) === 1) {
            // The server writes a number beyond its integers with a dot and nothing after it.
            $number = rtrim($match[1], '.');
            $fits = match ($type) {
                'bit' => $number === '0' || $number === '1',
                'bigint', 'int', 'smallint', 'tinyint' => ! str_contains($number, '.'),
                default => true,
            };

            if ($fits) {
                return [$number, false];
            }
        }

        return [$definition, true];
    }

    /**
     * A function of the user's or a sequence shows as two joined names, and so
     * does a method of a column. A partition function has one, after $partition.
     *
     * @param  list<string>  $methodColumns  Whose names may stand first of the two.
     */
    private function usesAnObject(string $sql, array $methodColumns = []): bool
    {
        // Strings and names in one pass, so that a quote or a bracket inside one starts nothing.
        $quoted = "/'(?:[^']++|'')*+'|\\[((?:[^\\]]++|\\]\\])*+)\\](\\.\\[(?:[^\\]]++|\\]\\])*+\\])?/";
        preg_match_all($quoted, $sql, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            // A second name follows only after a first, and a string has neither.
            if (($match[2] ?? '') !== '' && ! in_array(str_replace(']]', ']', $match[1] ?? ''), $methodColumns, true)) {
                return true;
            }
        }

        $code = preg_replace($quoted, ' ', $sql) ?? $sql;

        return stripos($code, '$partition.') !== false || stripos($code, 'NEXT VALUE FOR') !== false;
    }

    /**
     * Laravel's computed() cannot write NOT NULL, so a persisted column may be
     * NOT NULL only where the server infers that from its expression. Where the
     * user may not ask, it is taken to be declared.
     *
     * @return array<string, array<string, true>>
     */
    private function declaredNotNull(Connection $connection): array
    {
        $rows = $this->select($connection, 'select c.object_id, c.name, d.is_nullable, d.error_number
            from sys.computed_columns c
            join sys.tables t on t.object_id = c.object_id and t.schema_id = schema_id()
            outer apply sys.dm_exec_describe_first_result_set(
                N\'select \' + c.definition + N\' from \' + quotename(schema_name()) + N\'.\' + quotename(t.name), null, 0) d
            where c.is_persisted = 1 and c.is_nullable = 0');
        $tables = $this->tables($connection);
        $declared = [];

        foreach ($rows as $row) {
            $table = $tables[(string) $row['object_id']]['read'] ?? null;

            if ($table !== null && ($row['is_nullable'] !== '0' || $row['error_number'] !== null)) {
                $declared[$table][(string) $row['name']] = true;
            }
        }

        return $declared;
    }

    /**
     * The checks Laravel's enum() creates, and a problem for every other check.
     *
     * @param  array<string, Problem>  $problems
     * @return array<string, array<string, list<string>>> By table name, then column name.
     */
    private function enums(Connection $connection, array &$problems): array
    {
        $rows = $this->select($connection, 'select k.*, c.name as phema_column, y.name as phema_type, c.max_length as phema_length,
                (select count(*) from sys.check_constraints o where o.parent_object_id = k.parent_object_id
                    and o.parent_column_id = k.parent_column_id) as phema_checks
            from sys.check_constraints k
            join sys.tables t on t.object_id = k.parent_object_id and t.schema_id = schema_id()
            left join sys.columns c on c.object_id = k.parent_object_id and c.column_id = k.parent_column_id
            left join sys.types y on y.user_type_id = c.user_type_id
            order by k.parent_object_id, k.parent_column_id, k.definition');
        $tables = $this->tables($connection);
        $named = [];
        $unnamed = [];
        $enums = [];

        foreach ($rows as $row) {
            if ($row['is_system_named'] === '0') {
                $named[$row['parent_object_id']][(string) $row['name']] = true;
            }
        }

        foreach ($rows as $row) {
            $table = $tables[(string) $row['parent_object_id']]['read'] ?? null;

            if ($table === null) {
                continue;
            }

            // The server's names for unnamed checks are random.
            $name = (string) $row['name'];

            if ($row['is_system_named'] === '1') {
                $name = (string) ($unnamed[$table] = ($unnamed[$table] ?? 0) + 1);
                $name = $this->unused($name, $named[$row['parent_object_id']] ?? []);
            }
            $definition = $row['definition'] ?? throw $this->hidden($this->user($connection));
            $column = (string) $row['phema_column'];
            $value = "N'(?:[^']++|'')*+'";
            $comparison = preg_quote('['.str_replace(']', ']]', $column).']=', '/').$value;

            if ($row['phema_type'] === 'nvarchar' && $row['phema_length'] === '510' && $row['phema_checks'] === '1'
                && $row['is_disabled'] === '0' && $row['is_not_for_replication'] === '0'
                && preg_match("/^\\({$comparison}(?: OR {$comparison})*\\)$/", $definition) === 1) {
                preg_match_all('/'.preg_quote('['.str_replace(']', ']]', $column).']=', '/')."N'((?:[^']++|'')*+)'/", $definition, $matches);
                // Reported in reverse, and quotes stay doubled: Laravel writes the values as they are.
                $enums[$table][$column] = array_reverse($matches[1]);

                continue;
            }

            $this->add($problems, 'check', $table, $name, 'is a check constraint other than an enum');
        }

        return $enums;
    }

    /**
     * @param  array<string, Problem>  $problems
     * @return array<string, list<Index>>
     */
    private function readIndexes(Connection $connection, array &$problems): array
    {
        $tables = $this->tables($connection);
        $parts = $this->select($connection, 'select ic.*, c.name as phema_column, y.name as phema_type
            from sys.index_columns ic
            join sys.tables t on t.object_id = ic.object_id and t.schema_id = schema_id()
            join sys.columns c on c.object_id = ic.object_id and c.column_id = ic.column_id
            left join sys.types y on y.user_type_id = c.user_type_id
            order by ic.object_id, ic.index_id, ic.key_ordinal, ic.index_column_id');
        $columns = [];

        foreach ($parts as $part) {
            $columns["{$part['object_id']}.{$part['index_id']}"][] = $part;
        }

        $compressed = [];

        foreach ($this->select($connection, 'select p.* from sys.partitions p
                join sys.tables t on t.object_id = p.object_id and t.schema_id = schema_id()') as $partition) {
            if ($partition['data_compression'] !== '0' || ($partition['xml_compression'] ?? '0') !== '0') {
                $compressed["{$partition['object_id']}.{$partition['index_id']}"] = true;
            }
        }

        $rows = $this->select($connection, 'select i.*, s.type as phema_space, g.tessellation_scheme as phema_scheme,
                g.cells_per_object as phema_cells
            from sys.indexes i
            join sys.tables t on t.object_id = i.object_id and t.schema_id = schema_id()
            left join sys.data_spaces s on s.data_space_id = i.data_space_id
            left join sys.spatial_index_tessellations g on g.object_id = i.object_id and g.index_id = i.index_id
            order by i.object_id, i.name');
        $indexes = [];

        foreach ($rows as $row) {
            $table = $tables[(string) $row['object_id']]['read'] ?? null;
            $id = "{$row['object_id']}.{$row['index_id']}";

            if ($table === null) {
                continue;
            }

            if ($row['phema_space'] === 'PS') {
                $this->add($problems, 'partition', null, $table, 'is partitioned');
            }

            // Type 0 is the heap, the table's rows where there is no clustered index.
            if ($row['type'] === '0') {
                // A memory-optimised table, reported as a whole, has its locks off by design.
                $memory = $tables[(string) $row['object_id']]['row']['is_memory_optimized'] === '1';

                foreach ($memory ? [] : $this->departures($row, self::INDEX_COLUMNS) as $column => $reason) {
                    $this->add($problems, 'option', $table, $this->attribute($column), $reason);
                }

                if (isset($compressed[$id])) {
                    $this->add($problems, 'option', $table, 'compression', 'is compressed');
                }

                continue;
            }

            $primary = $row['is_primary_key'] === '1';
            $type = (int) $row['type'];
            $spatial = $type === 4;
            $keys = [];
            $reasons = array_values($this->departures($row, self::INDEX_COLUMNS));

            if (! in_array($type, [1, 2, 4], true)) {
                $reasons[] = self::INDEX_TYPES[$type] ?? "is an index of the unknown type {$type}";
            } elseif ($primary && $type !== 1) {
                $reasons[] = 'is not clustered, and the schema builder creates primary keys clustered';
            } elseif (! $primary && $type === 1) {
                $reasons[] = 'is a clustered index that is not the primary key';
            }

            foreach ($columns[$id] ?? [] as $part) {
                if ($part['is_included_column'] === '1') {
                    $reasons[] = 'has INCLUDE columns';
                } else {
                    $keys[] = (string) $part['phema_column'];
                }

                if ($part['is_descending_key'] === '1') {
                    $reasons[] = 'sorts a column in descending order';
                }

                if ($spatial && $part['phema_type'] !== 'geography') {
                    $reasons[] = 'is a spatial index on geometry, whose bounding box the schema builder cannot write';
                } elseif ($spatial && ($row['phema_scheme'] !== 'GEOGRAPHY_AUTO_GRID' || $row['phema_cells'] !== '12')) {
                    $reasons[] = 'is a spatial index with a grid of its own';
                }
            }

            if (isset($compressed[$id])) {
                $reasons[] = 'is compressed';
            }

            if ($reasons !== []) {
                foreach ($reasons as $reason) {
                    $this->add($problems, $primary ? 'primary' : 'index', $primary ? null : $table, $primary ? $table : (string) $row['name'], $reason);
                }

                continue;
            }

            $indexes[$table][] = new Index(
                name: $primary ? 'primary' : (string) $row['name'],
                columns: $keys,
                kind: match (true) {
                    $primary => 'primary',
                    $spatial => 'spatial',
                    $row['is_unique'] === '1' => 'unique',
                    default => 'index',
                },
                algorithm: null,
                language: null,
                nullsNotDistinct: false,
                deferrable: null,
            );
        }

        return $indexes;
    }

    /**
     * A key added "with nocheck" treats new rows like any other, and a database
     * that is loaded has no old ones.
     *
     * @param  array<string, Problem>  $problems
     */
    private function foreignKeyProblems(Connection $connection, array &$problems): void
    {
        $tables = $this->tables($connection);

        foreach ($this->select($connection, 'select k.parent_object_id, k.name, k.is_disabled, k.is_not_for_replication
                from sys.foreign_keys k
                join sys.tables t on t.object_id = k.parent_object_id and t.schema_id = schema_id()
                order by k.name') as $row) {
            $table = $tables[(string) $row['parent_object_id']]['read'] ?? null;

            if ($table === null) {
                continue;
            }

            if ($row['is_disabled'] === '1') {
                $this->add($problems, 'foreign', $table, (string) $row['name'], 'is disabled');
            }

            if ($row['is_not_for_replication'] === '1') {
                $this->add($problems, 'foreign', $table, (string) $row['name'], 'is not for replication');
            }
        }
    }

    /**
     * @param  array<string, Problem>  $problems
     */
    private function statisticsProblems(Connection $connection, array &$problems): void
    {
        $tables = $this->tables($connection);

        foreach ($this->select($connection, 'select s.* from sys.stats s
                join sys.tables t on t.object_id = s.object_id and t.schema_id = schema_id()
                order by s.name') as $row) {
            $table = $tables[(string) $row['object_id']]['read'] ?? null;

            if ($table === null) {
                continue;
            }

            if ($row['user_created'] === '1') {
                $this->add($problems, 'statistics', $table, (string) $row['name'], 'statistics made by hand are not supported');
            }

            if ($row['no_recompute'] === '1') {
                $this->add($problems, 'statistics', $table, (string) $row['name'], 'are not recomputed');
            }

            if (($row['is_incremental'] ?? '0') === '1') {
                $this->add($problems, 'statistics', $table, (string) $row['name'], 'are incremental');
            }

            if (($row['has_persisted_sample'] ?? '0') === '1') {
                $this->add($problems, 'statistics', $table, (string) $row['name'], 'keep their sample size');
            }
        }
    }

    /**
     * Comments and other extended properties on tables, their columns and their
     * constraints. Laravel's comment() does nothing on SQL Server, so a comment
     * cannot be written.
     *
     * @param  array<string, Problem>  $problems
     */
    private function propertyProblems(Connection $connection, array &$problems): void
    {
        $tables = $this->tables($connection);

        foreach ($this->select($connection, 'select coalesce(o.parent_object_id, p.major_id) as object_id, p.name,
                    c.name as phema_column, o.name as phema_constraint
                from sys.extended_properties p
                left join sys.objects o on o.object_id = p.major_id and o.parent_object_id <> 0
                left join sys.columns c on c.object_id = p.major_id and c.column_id = p.minor_id
                where p.class = 1 and p.name <> \'microsoft_database_tools_support\'
                order by case when o.name is null then 0 else 1 end, p.minor_id, o.name, p.name') as $row) {
            $table = $tables[(string) $row['object_id']]['read'] ?? null;

            if ($table === null) {
                continue;
            }

            $of = $row['phema_column'] ?? $row['phema_constraint'];
            $property = $row['name'] === 'MS_Description' && $row['phema_constraint'] === null ? 'comment' : "property.{$row['name']}";

            $name = $of === null ? $property : "{$of}.{$property}";
            // A column's comes first and keeps the name.
            $name = $this->unused($name, [], fn (string $name): bool => isset($problems["option:{$table}.{$name}"]));

            $this->add($problems, 'option', $table, $name, $property === 'comment'
                ? 'has a comment, which the schema builder cannot write on SQL Server'
                : "has the extended property {$row['name']}");
        }
    }

    /**
     * What stands beside the tables, in the schema or for the whole database.
     *
     * @param  array<string, Problem>  $problems
     */
    private function objectProblems(Connection $connection, array &$problems): void
    {
        $tables = $this->tables($connection);
        // Tables and their constraints are read elsewhere, and internal tables and statistics
        // trees are the server's.
        $objects = $this->select($connection, "select o.type, o.name, o.parent_object_id, p.type as phema_parent
            from sys.objects o
            left join sys.objects p on p.object_id = o.parent_object_id
            where o.schema_id = schema_id() and o.is_ms_shipped = 0
                and o.type not in ('U', 'PK', 'UQ', 'F', 'C', 'IT', 'S', 'TT', 'ST') and not (o.type = 'D' and o.parent_object_id <> 0)
                and not ".sprintf(self::TOOL, 'o.object_id').'
            order by o.name');

        foreach ($objects as $row) {
            $type = rtrim((string) $row['type']);
            [$kind, $reason] = self::OBJECTS[$type] ?? ['object', "is an object of the unknown type {$type}"];
            $table = null;

            if ($kind === 'trigger') {
                $table = $tables[(string) $row['parent_object_id']]['read'] ?? null;

                // A view's triggers go with it; a table that is not read has its own problems, or none.
                if ($table === null) {
                    continue;
                }
            }

            $this->add($problems, $kind, $table, (string) $row['name'], $reason);
        }

        // A wipe drops the views of every schema where it is asked to drop views, and the file holds none.
        foreach ($this->select($connection, 'select schema_name(v.schema_id) as phema_schema, v.name from sys.views v
                where v.schema_id <> schema_id() and v.is_ms_shipped = 0 and not '.sprintf(self::TOOL, 'v.object_id').'
                order by 1, 2') as $row) {
            $this->add($problems, 'view', null, "{$row['phema_schema']}.{$row['name']}", 'is in another schema');
        }

        $kinds = [
            'type' => 'types are not supported',
            'xmlschema' => 'XML schema collections are not supported',
            'trigger' => 'database triggers are not supported',
        ];

        foreach ($this->select($connection, "select 'type' as kind, name from sys.types where schema_id = schema_id() and is_user_defined = 1
                union all select 'xmlschema', name collate database_default from sys.xml_schema_collections where schema_id = schema_id()
                union all select 'trigger', name from sys.triggers where parent_class = 0 and is_ms_shipped = 0
                order by 1, 2") as $row) {
            $this->add($problems, (string) $row['kind'], null, (string) $row['name'], $kinds[(string) $row['kind']]);
        }
    }

    /**
     * @param  Row  $row  A whole catalog row, and columns of ours named "phema_...".
     * @param  array<string, ?array{?string, string}>  $known  As TABLE_COLUMNS.
     * @return array<string, string> Why, by each column that does not hold what it should.
     */
    private function departures(array $row, array $known): array
    {
        $departures = [];

        foreach ($row as $column => $value) {
            if (str_starts_with($column, 'phema_')) {
                continue;
            }

            if (! array_key_exists($column, $known)) {
                if (! in_array($value, [null, '', '0'], true)) {
                    $departures[$column] = "has {$column} set to {$value}, which Phema does not know";
                }
            } elseif ($known[$column] !== null && $value !== $known[$column][0]) {
                $departures[$column] = $known[$column][1];
            }
        }

        return $departures;
    }

    /**
     * The name a catalog column has in a problem's key.
     */
    private function attribute(string $column): string
    {
        return match ($column) {
            'rule_object_id' => 'rule',
            'xml_collection_id' => 'xml_schema',
            'generated_always_type' => 'generated_always',
            'encryption_type' => 'encryption',
            'ledger_view_column_type' => 'ledger',
            default => preg_replace('/^(is|has|uses)_/', '', $column) ?? $column,
        };
    }

    /**
     * The name, or with "#2", "#3" and so on the first that stands for nothing
     * else yet: "ignore" must not hide two things under one key.
     *
     * @param  array<array-key, true>  $taken
     * @param  ?\Closure(string): bool  $isTaken
     */
    private function unused(string $name, array $taken, ?\Closure $isTaken = null): string
    {
        $candidate = $name;

        for ($number = 2; isset($taken[$candidate]) || ($isTaken !== null && $isTaken($candidate)); $number++) {
            $candidate = "{$name}#{$number}";
        }

        return $candidate;
    }

    /**
     * One problem for each key, with all its reasons.
     *
     * @param  array<string, Problem>  $problems
     */
    private function add(array &$problems, string $kind, ?string $table, string $name, string $reason): void
    {
        $key = (new Problem($kind, $table, $name, $reason))->key();
        $earlier = isset($problems[$key]) ? explode('; ', $problems[$key]->reason) : [];

        $problems[$key] = new Problem($kind, $table, $name, implode('; ', array_unique([...$earlier, $reason])));
    }

    private function user(Connection $connection): string
    {
        return (string) $this->select($connection, 'select user_name() as name')[0]['name'];
    }

    /**
     * A query is sent once. Values come back as strings or not, as the driver and
     * the connection have it, so all are made strings.
     *
     * @return list<Row>
     */
    private function select(Connection $connection, string $sql): array
    {
        $read = $this->read[$connection] ?? [];

        if (! isset($read[$sql])) {
            $rows = [];

            foreach ($connection->selectFromWriteConnection($sql) as $row) {
                $values = [];

                foreach ((array) $row as $name => $value) {
                    $values[(string) $name] = match (true) {
                        $value === null => null,
                        is_bool($value) => $value ? '1' : '0',
                        is_scalar($value) => (string) $value,
                        default => throw new RuntimeException("The catalog value [{$name}] is not a single value."),
                    };
                }

                $rows[] = $values;
            }

            $read[$sql] = $rows;
            $this->read[$connection] = $read;
        }

        return $read[$sql];
    }
}
