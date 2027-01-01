<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Phema\Model\Problem;
use Phema\Read\SchemaReader;
use Phema\Read\SqlServerInspector;
use Phema\Read\TableListing;
use Phema\Tests\Support\Ddl;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\FakeTypeMap;
use Phema\Tests\Support\SqlServerCatalog;
use Phema\Translate\Ignore;
use Phema\Translate\Translator;

$plan = Engines::only('sqlsrv');

if ($plan->run === []) {
    foreach ($plan->skip as $reason) {
        test('the SQL Server inspector')->skip($reason);
    }

    return;
}

/** Everything the builder can create that the inspector has to hand over. */
function builderTables(Connection $connection): void
{
    $schema = $connection->getSchemaBuilder();
    $schema->create('users', function (Blueprint $table): void {
        $table->id();
        $table->uuid('uuid')->unique();
        $table->string('email');
        $table->string('note', 100)->nullable()->default("it's");
        // Laravel writes enum values as they are, so a quote is given doubled.
        $table->enum('kind', ['b', "a''x", 'c']);
        $table->integer('count')->default(-5);
        $table->boolean('active')->default(true);
        $table->decimal('rate', 8, 2)->default(1.5);
        $table->timestamp('at', 3)->useCurrent();
        $table->date('day')->useCurrent();
        $table->float('ratio');
        $table->geography('place');
        $table->binary('hash', 32, true)->nullable();
        $table->text('body')->nullable();
        $table->computed('doubled', '[count]*2')->persisted();
        $table->computed('upper_email', 'upper([email])');
        $table->index(['email', 'count']);
        $table->spatialIndex('place');
    });
    $schema->create('posts', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('user_id')->constrained()->cascadeOnDelete();
        $table->foreignId('editor_id')->nullable()->constrained('users');
    });
}

it('finds nothing wrong with what the builder creates, and reads it all', function () {
    SqlServerCatalog::with('select 1', function (Connection $connection): void {
        builderTables($connection);
        $inspector = new SqlServerInspector;

        expect(SqlServerCatalog::problemKeys($connection))->toBe([]);

        $facts = $inspector->columnFacts($connection)['users'];

        $literal = fn (string $value): array => ['default' => $value, 'defaultIsExpression' => false];
        $expression = fn (string $sql): array => ['default' => $sql, 'defaultIsExpression' => true];

        expect($facts['note'])->toMatchArray($literal("it's"))
            ->and($facts['count'])->toMatchArray($literal('-5'))
            ->and($facts['active'])->toMatchArray($literal('1'))
            ->and($facts['rate'])->toMatchArray($literal('1.5'))
            ->and($facts['at'])->toMatchArray($expression('(getdate())'))
            ->and($facts['day'])->toMatchArray($expression('(CONVERT([date],getdate()))'))
            // In the migration's order, and unescaped.
            ->and($facts['kind'])->toMatchArray(['enum' => ['b', "a'x", 'c']])
            ->and($facts['doubled'])->toMatchArray(['generated' => '([count]*(2))', 'stored' => true])
            ->and($facts['upper_email'])->toMatchArray(['generated' => '(upper([email]))', 'stored' => false])
            ->and($facts['id'])->toMatchArray(['autoIncrement' => true])
            ->and($facts['email'])->toMatchArray(['collation' => null]);

        $indexes = [];

        foreach ($inspector->indexes($connection)['users'] as $index) {
            $indexes[$index->name] = [$index->kind, $index->columns];
        }

        expect($indexes)->toBe([
            'primary' => ['primary', ['id']],
            'users_email_count_index' => ['index', ['email', 'count']],
            'users_place_spatialindex' => ['spatial', ['place']],
            'users_uuid_unique' => ['unique', ['uuid']],
        ]);

        // The reader takes all of it: nothing is left over that it did not read.
        $database = (new SchemaReader)->read($connection, new SqlServerInspector, 'migrations');
        $keys = [];

        foreach ($database->tables as $table) {
            foreach ($table->foreignKeys as $key) {
                $keys[] = [$table->name, $key->columns, $key->table, $key->references, $key->onDelete, $key->onUpdate];
            }
        }

        expect($database->problems)->toBe([])
            ->and($keys)->toBe([
                ['posts', ['editor_id'], 'users', ['id'], null, null],
                ['posts', ['user_id'], 'users', ['id'], 'cascade', null],
            ]);
    });
});

it('reports what Laravel cannot write', function (string $ddl, array $keys) {
    SqlServerCatalog::with($ddl, function (Connection $connection) use ($keys): void {
        expect(SqlServerCatalog::problemKeys($connection))->toBe($keys);

        // The reader gets through all of it, and passes every problem on.
        $database = (new SchemaReader)->read($connection, new SqlServerInspector, 'migrations');

        expect(array_map(fn (Problem $problem): string => $problem->key(), $database->problems))->toContain(...$keys);
    });
})->with([
    // Types (1.2); those the builder has no call for are the type map's to refuse.
    'an alias type' => ['create type dbo.code from nvarchar(5)
        GO
        create table t (a dbo.code)', ['column:t.a', 'type:code']],
    // Defaults (2.1)
    'a default of a function' => ['create function dbo.one() returns int as begin return 1 end
        GO
        create table t (a int default dbo.one())', ['column:t.a', 'function:one']],
    'a default of a sequence' => ['create sequence dbo.s as int
        GO
        create table t (a int default (next value for dbo.s))', ['column:t.a', 'sequence:s']],
    'a bound default' => ['create default dbo.zero as 0
        GO
        create table t (a int)
        GO
        exec sp_bindefault \'dbo.zero\', \'t.a\'', ['default:zero', 'option:t.a.default']],
    'a bound rule' => ['create rule dbo.positive as @v > 0
        GO
        create table t (a int)
        GO
        exec sp_bindrule \'dbo.positive\', \'t.a\'', ['option:t.a.rule', 'rule:positive']],
    // Computed columns (2.2)
    'a persisted column declared not null' => ['create table t (a int null, b as (isnull(a, 0)) persisted not null, c as (a) persisted not null, n int not null, d as (n + 1) persisted not null, e as (a) persisted)', ['column:t.c', 'column:t.d']],
    'a column computed by a function' => ['create function dbo.one() returns int as begin return 1 end
        GO
        create table t (b int, a as dbo.one())', ['column:t.a', 'function:one']],
    'a default and computed columns of a partition function' => ['create partition function pf (int) as range for values (1)
        create partition function [p]]f] (int) as range for values (1)
        GO
        create table t (a int, b as ($partition.pf(a)), c as ($PARTITION.[p]]f](a)) persisted, d int default ($partition.pf(3)))', ['column:t.b', 'column:t.c', 'column:t.d']],
    // Identity (2.4)
    'identity from another start' => ['create table t (a int identity(5, 1) primary key)', ['option:t.a.identity']],
    'identity by another step' => ['create table t (a int identity(1, 2) primary key)', ['option:t.a.identity']],
    'identity on a decimal' => ['create table t (a decimal(10, 0) identity primary key)', ['option:t.a.identity_type']],
    'identity not for replication' => ['create table t (a int identity not for replication primary key)', ['option:t.a.identity_replication']],
    // Checks (2.5)
    'a check of another form' => ['create table t (a int check (a > 0), constraint named check (a < 10))', ['check:t.1', 'check:t.named']],
    'an enum check on a computed column, which computed() cannot carry' => ["create table t (a nvarchar(9), c as (convert(nvarchar(255), a)) persisted check (c in (N'x', N'y')))", ['check:t.1']],
    'an enum of another length' => ["create table t (a nvarchar(10) check (a in (N'x', N'y')))", ['check:t.1']],
    'an enum without N' => ["create table t (a nvarchar(255) check (a in ('x', 'y')))", ['check:t.1']],
    'a negated enum' => ["create table t (a nvarchar(255) check (a not in (N'x')))", ['check:t.1']],
    'an enum with a second check' => ["create table t (a nvarchar(255) check (a in (N'x', N'y')), constraint other check (len(a) > 0))", ['check:t.1', 'check:t.other']],
    'a disabled enum' => ["create table t (a nvarchar(255), constraint e check (a in (N'x')))
        GO
        alter table t nocheck constraint e", ['check:t.e']],
    'an enum not for replication' => ["create table t (a nvarchar(255), constraint e check not for replication (a in (N'x')))", ['check:t.e']],
    // Indexes (3)
    'a non-clustered primary key' => ['create table t (a int primary key nonclustered)', ['primary:t']],
    'a clustered index' => ['create table t (a int)
        create clustered index i on t (a)', ['index:t.i']],
    'included, filtered and descending' => ['create table t (a int, b int)
        create index inc on t (a) include (b)
        create index fil on t (a) where a > 0
        create index des on t (a desc)', ['index:t.des', 'index:t.fil', 'index:t.inc']],
    'a hypothetical index' => ['create table t (a int)
        create index i on t (a) with (statistics_only = -1)', ['index:t.i']],
    'a disabled index' => ['create table t (a int)
        create index i on t (a)
        alter index i on t disable', ['index:t.i']],
    'columnstore' => ['create table t (a int)
        create columnstore index i on t (a)
        create table u (a int)
        create clustered columnstore index c on u', ['index:t.i', 'index:u.c']],
    'an XML index' => ['create table t (a int primary key, x xml)
        create primary xml index i on t (x)', ['index:t.i']],
    'index settings' => ['create table t (a int, b int, c int, d int, e int, f int)
        create index fill on t (a) with (fillfactor = 70)
        create index padded on t (b) with (pad_index = on, fillfactor = 100)
        create unique index dup on t (c) with (ignore_dup_key = on)
        create index rows on t (d) with (allow_row_locks = off)
        create index pages on t (e) with (allow_page_locks = off)
        create index zipped on t (f) with (data_compression = page)', ['index:t.dup', 'index:t.fill', 'index:t.padded', 'index:t.pages', 'index:t.rows', 'index:t.zipped']],
    'spatial indexes' => ['create table t (a int primary key, g geometry, h geography)
        create spatial index flat on t (g) with (bounding_box = (0, 0, 1, 1))
        GO
        create spatial index grid on t (h) using geography_grid with (cells_per_object = 20)', ['index:t.flat', 'index:t.grid']],
    // Foreign keys (4)
    'a disabled key and one not for replication' => ['create table p (id int primary key)
        create table t (a int constraint off_key references p, b int constraint nfr references p not for replication)
        alter table t nocheck constraint off_key', ['foreign:t.nfr', 'foreign:t.off_key']],
    // Tables (7)
    'a temporal table' => ['create table t (id int primary key, s datetime2 generated always as row start hidden,
        e datetime2 generated always as row end, period for system_time (s, e)) with (system_versioning = on (history_table = dbo.h))', [
        'index:h.ix_h', 'option:t.e.generated_always', 'option:t.s.generated_always', 'option:t.s.hidden', 'table:h', 'table:t',
    ]],
    'a memory-optimized table' => ['declare @file nvarchar(400) = N\'/var/opt/mssql/data/\' + db_name() + N\'_mo\'
        alter database current add filegroup mo contains memory_optimized_data
        exec (N\'alter database current add file (name = mo, filename = \'\'\' + @file + N\'\'\') to filegroup mo\')
        GO
        create table t (id int primary key nonclustered) with (memory_optimized = on)', ['primary:t', 'table:t']],
    'graph tables' => ['create table n (a int) as node
        create table e (a int) as edge', ['table:e', 'table:n']],
    'partitioning' => ['create partition function f (int) as range for values (1)
        GO
        create partition scheme s as partition f all to ([primary])
        GO
        create table t (a int) on s (a)', ['partition:t']],
    'compression of a table' => ['create table t (a int) with (data_compression = row)', ['option:t.compression']],
    'ANSI_NULLS off' => ['set ansi_nulls off
        GO
        create table t (a int)
        GO
        set ansi_nulls on', ['option:t.ansi_nulls']],
    'ANSI_PADDING off' => ['set ansi_padding off
        GO
        create table t (a varbinary(5), b int)
        GO
        set ansi_padding on', ['option:t.a.ansi_padding']],
    'lock settings' => ["create table t (a int)
        alter table t set (lock_escalation = disable)
        create table u (a nvarchar(max))
        exec sp_tableoption 'u', 'table lock on bulk load', 1
        exec sp_tableoption 'u', 'large value types out of row', 1
        create table v (a text)
        exec sp_tableoption 'v', 'text in row', 'on'", [
        'option:t.lock_escalation', 'option:u.large_value_types_out_of_row', 'option:u.lock_on_bulk_load', 'option:v.text_in_row_limit',
    ]],
    'change tracking' => ['alter database current set change_tracking = on
        GO
        create table t (a int primary key)
        GO
        alter table t enable change_tracking', ['option:t.change_tracking']],
    // Columns (7)
    'column attributes' => ["create table t (a int sparse null, s xml column_set for all_sparse_columns,
        g uniqueidentifier rowguidcol, m nvarchar(20) masked with (function = 'default()'))", [
        'option:t.a.sparse', 'option:t.g.rowguidcol', 'option:t.m.masked', 'option:t.s.column_set',
    ]],
    'an XML schema collection' => ["create xml schema collection dbo.c as N'<schema xmlns=\"http://www.w3.org/2001/XMLSchema\"><element name=\"a\" type=\"string\"/></schema>'
        GO
        create table t (x xml(dbo.c))", ['option:t.x.xml_schema', 'xmlschema:c']],
    'an encrypted column' => ["create column master key k1 with (key_store_provider_name = 'MSSQL_CERTIFICATE_STORE', key_path = 'CurrentUser/My/none')
        create column encryption key k2 with values (column_master_key = k1, algorithm = 'RSA_OAEP', encrypted_value = 0x01)
        GO
        create table t (a int encrypted with (column_encryption_key = k2, encryption_type = deterministic, algorithm = 'AEAD_AES_256_CBC_HMAC_SHA_256') null)", ['option:t.a.encryption']],
    // Objects (7)
    'views, procedures and functions' => ['create table t (a int)
        GO
        create view v as select a from t
        GO
        create view hidden with encryption as select a from t
        GO
        create procedure p as select 1
        GO
        create function f() returns table as return (select 1 as a)
        GO
        create function m() returns @r table (a int) as begin return end', ['function:f', 'function:m', 'procedure:p', 'view:hidden', 'view:v']],
    'synonyms, sequences and queues' => ['create synonym dbo.s for sys.objects
        create sequence dbo.q
        create queue dbo.messages', ['queue:messages', 'sequence:q', 'synonym:s']],
    'a table type' => ['create type dbo.rows as table (a int)', ['type:rows']],
    'a security policy' => ['create function dbo.allow(@a int) returns table with schemabinding as return (select 1 as ok)
        GO
        create table dbo.t (a int)
        GO
        create security policy dbo.p add filter predicate dbo.allow(a) on dbo.t', ['function:allow', 'policy:p']],
    'triggers' => ['create table t (a int)
        GO
        create trigger trg on t after insert as select 1
        GO
        create trigger ddl on database for create_table as select 1', ['trigger:ddl', 'trigger:t.trg']],
    'incremental statistics, whose tree the server keeps as an object' => ['create partition function f (int) as range for values (1)
        GO
        create partition scheme s as partition f all to ([primary])
        GO
        create table t (a int) on s (a)
        create index ix on t (a) with (statistics_incremental = on) on s (a)', ['partition:t', 'statistics:t.ix']],
    'a check named like the number of an unnamed one' => ['create table t (a int check (a > 0), constraint [1] check (a < 10))', ['check:t.1', 'check:t.1#2']],
    'a column and a constraint of one name with one property' => ["create table t (a int constraint a default 1)
        exec sp_addextendedproperty N'foo', N'x', N'SCHEMA', N'dbo', N'TABLE', N't', N'COLUMN', N'a'
        exec sp_addextendedproperty N'foo', N'y', N'SCHEMA', N'dbo', N'TABLE', N't', N'CONSTRAINT', N'a'", [
        'option:t.a.property.foo', 'option:t.a.property.foo#2',
    ]],
    'statistics' => ['create table t (a int, b int)
        create statistics s on t (a)
        create index i on t (b) with (statistics_norecompute = on)', ['statistics:t.i', 'statistics:t.s']],
    'comments and properties' => ["create table t (a int constraint c_a default 1)
        exec sp_addextendedproperty N'MS_Description', N'x', N'SCHEMA', N'dbo', N'TABLE', N't'
        exec sp_addextendedproperty N'MS_Description', N'y', N'SCHEMA', N'dbo', N'TABLE', N't', N'COLUMN', N'a'
        exec sp_addextendedproperty N'owner', N'z', N'SCHEMA', N'dbo', N'TABLE', N't'
        exec sp_addextendedproperty N'MS_Description', N'w', N'SCHEMA', N'dbo', N'TABLE', N't', N'CONSTRAINT', N'c_a'", [
        'option:t.a.comment', 'option:t.c_a.property.MS_Description', 'option:t.comment', 'option:t.property.owner',
    ]],
    'change data capture' => ['create table t (id int primary key)
        exec sys.sp_cdc_enable_db
        exec sys.sp_cdc_enable_table @source_schema = \'dbo\', @source_name = \'t\', @role_name = null', [
        'option:t.id.replicated', 'option:t.replicated', 'option:t.replication_filter', 'option:t.tracked_by_cdc',
    ]],
    'a security policy of another schema' => ['create table dbo.t (a int)
        GO
        create schema other
        GO
        create function other.allow(@a int) returns table with schemabinding as return (select 1 as ok)
        GO
        create security policy other.p add filter predicate other.allow(a) on dbo.t', ['policy:t.other.p']],
    'a table named as the diagram table' => ['create table sysdiagrams (a int)', ['table:sysdiagrams']],
]);

it('reads a literal default as its value, and any other as the server\'s SQL', function () {
    $columns = [
        // Definition as written, and what is read: the default, and whether it is an expression.
        'text' => ["nvarchar(20) default 'it''s'", "it's", false],
        'unicode' => ["nvarchar(20) default N'日'", '日', false],
        'number' => ['int default 5', '5', false],
        'negative' => ['int default -5', '-5', false],
        'quoted' => ["int default '5'", '5', false],
        'big' => ['bigint default 9223372036854775807', '9223372036854775807', false],
        'huge' => ['decimal(20,0) default 9223372036854775807', '9223372036854775807', false],
        'decimal' => ['decimal(8,2) default 1.5', '1.5', false],
        'bit' => ['bit default 0', '0', false],
        'two' => ['bit default 2', '((2))', true],
        'fraction' => ['int default 1.5', '((1.5))', true],
        'exponent' => ['float default 1e10', '((1.0000000000000000e+010))', true],
        'numbered' => ['nvarchar(5) default 5', '((5))', true],
        'nothing' => ['int default null', null, false],
        'called' => ['uniqueidentifier default newid()', '(newid())', true],
        'joined' => ["nvarchar(20) default 'a' + 'b'", "('a'+'b')", true],
        'bracketed' => ["nvarchar(20) default '[a].[b]'", '[a].[b]', false],
    ];
    $ddl = implode(', ', array_map(fn (string $name, array $column): string => "[{$name}] {$column[0]}", array_keys($columns), $columns));

    SqlServerCatalog::with("create table t ({$ddl})", function (Connection $connection) use ($columns): void {
        $facts = (new SqlServerInspector)->columnFacts($connection)['t'];

        foreach ($columns as $name => [, $default, $expression]) {
            expect([$name, $facts[$name]['default'] ?? null, $facts[$name]['defaultIsExpression'] ?? null])->toBe([$name, $default, $expression]);
        }

        expect(SqlServerCatalog::problemKeys($connection))->toBe([]);
    });
});

it('tells a method of a column from a function', function () {
    SqlServerCatalog::with("create table t ([g]]] geometry, h hierarchyid, [it's] int, a as [g]]].STArea(), b as h.GetLevel(), c as [g]]].STX,
        d as ([it's] + 1), e as ('[x].[y]' + N'next value for \$partition.pf'), [\$partition.f] int, i as ([\$partition.f] + 1))", function (Connection $connection): void {
        expect(SqlServerCatalog::problemKeys($connection))->toBe([]);
    });
});

it('takes no function for a method where a column is called like its schema', function () {
    SqlServerCatalog::with('create function dbo.one() returns int as begin return 1 end
        GO
        create table t (dbo geometry, a as dbo.one())', function (Connection $connection): void {
        expect(SqlServerCatalog::problemKeys($connection))->toBe(['column:t.a', 'function:one']);
    });
});

it('reads a collation only where it differs from the database\'s', function () {
    SqlServerCatalog::with('create table t (a nvarchar(5), b nvarchar(5) collate Latin1_General_BIN2)', function (Connection $connection): void {
        expect(array_column((new SqlServerInspector)->columnFacts($connection)['t'], 'collation'))->toBe([null, 'Latin1_General_BIN2']);
    });
});

it('takes a unique constraint for an index, and keys and enums added without checking old rows', function () {
    SqlServerCatalog::with("create table p (id int primary key, a int constraint u unique)
        create table t (p int, k nvarchar(255))
        alter table t with nocheck add constraint f foreign key (p) references p, constraint c check (k in (N'x'))", function (Connection $connection): void {
        $inspector = new SqlServerInspector;

        expect(SqlServerCatalog::problemKeys($connection))->toBe([])
            ->and(array_column($inspector->indexes($connection)['p'], 'kind', 'name'))->toBe(['primary' => 'primary', 'u' => 'unique'])
            ->and($inspector->columnFacts($connection)['t']['k'])->toMatchArray(['enum' => ['x']]);
    });
});

it('reports what only newer servers have', function (string $ddl, int $since, array $keys) {
    SqlServerCatalog::with('select 1', function (Connection $connection) use ($ddl, $since, $keys): void {
        // An older server has no such thing, and says so.
        if ((int) $connection->getServerVersion() < $since) {
            expect(fn () => Ddl::run($connection, $ddl))->toThrow(PDOException::class);

            return;
        }

        Ddl::run($connection, $ddl);

        expect(SqlServerCatalog::problemKeys($connection))->toBe($keys);
    });
})->with([
    'a sensitivity classification' => ['create table t (a int, b nvarchar(20))
        add sensitivity classification to t.b with (label = \'x\')', 15, ['option:t.b.sensitivity']],
    'a ledger table' => ['create table t (a int) with (ledger = on (append_only = on))', 16, [
        'option:t.ledger_start_sequence_number.generated_always', 'option:t.ledger_start_sequence_number.hidden',
        'option:t.ledger_start_transaction_id.generated_always', 'option:t.ledger_start_transaction_id.hidden',
        'table:t', 'view:t_Ledger',
    ]],
    'a JSON index' => ['create table t (id int primary key, j json)
        create json index i on t (j)', 17, ['index:t.i']],
    'an index optimised for sequential keys' => ['create table t (a int)
        create index i on t (a) with (optimize_for_sequential_key = on)', 15, ['index:t.i']],
]);

it('reads types as they are declared', function () {
    SqlServerCatalog::with('select 1', function (Connection $connection): void {
        $connection->getSchemaBuilder()->create('t', function (Blueprint $table): void {
            $table->string('a');
            $table->char('b', 10);
            $table->longText('c');
            $table->dateTime('d', 3);
            $table->dateTimeTz('e', 7);
            $table->time('f', 0);
            $table->decimal('g', 12, 4);
            $table->float('h');
            $table->binary('i');
            $table->binary('j', 16);
        });

        expect(array_column((new TableListing($connection))->columns('t'), 'type'))->toBe([
            'nvarchar(255)', 'nchar(10)', 'nvarchar(max)', 'datetime2(3)', 'datetimeoffset(7)', 'time(7)',
            'decimal(12,4)', 'float(53)', 'varbinary(max)', 'varbinary(16)',
        ]);
    });
});

it('reads foreign keys one row per column, in the order of the key', function () {
    SqlServerCatalog::with('create table p ([b,1] int not null, a int not null, primary key ([b,1], a))
        create table t (x int, y int, constraint k foreign key (y, x) references p ([b,1], a) on delete set null on update cascade)', function (Connection $connection): void {
        expect((new TableListing($connection))->foreignKeys('t'))->toBe([[
            'name' => 'k',
            'columns' => ['y', 'x'],
            'foreign_schema' => 'dbo',
            'foreign_table' => 'p',
            'foreign_columns' => ['b,1', 'a'],
            'on_update' => 'cascade',
            'on_delete' => 'set null',
        ]]);
    });
});

it('reports types the builder has no call for by name, for the type map to refuse', function () {
    SqlServerCatalog::with('create table t (a money, b smallmoney, c xml, d sql_variant, e hierarchyid, f rowversion, g sysname, h smalldatetime, i ntext, j image)', function (Connection $connection): void {
        $listing = new TableListing($connection);

        expect(array_column($listing->columns('t'), 'type'))->toBe([
            'money', 'smallmoney', 'xml', 'sql_variant', 'hierarchyid', 'timestamp', 'sysname', 'smalldatetime', 'ntext', 'image',
        ]);
    });
});

it('leaves out what Management Studio adds for its diagrams', function () {
    // Management Studio does not run here; these are the objects and the property it is documented to add.
    SqlServerCatalog::with("create table sysdiagrams (name sysname, diagram_id int identity primary key, definition varbinary(max))
        GO
        create procedure dbo.sp_helpdiagrams as select 1
        GO
        exec sp_addextendedproperty N'microsoft_database_tools_support', 1, N'SCHEMA', N'dbo', N'TABLE', N'sysdiagrams'
        exec sp_addextendedproperty N'microsoft_database_tools_support', 1, N'SCHEMA', N'dbo', N'PROCEDURE', N'sp_helpdiagrams'", function (Connection $connection): void {
        $inspector = new SqlServerInspector;

        expect(SqlServerCatalog::problemKeys($connection))->toBe([])
            ->and($inspector->indexes($connection))->toBe([])
            ->and($inspector->columnFacts($connection))->toBe([]);
    });
});

it('does not take a comment of an index for one of a column', function () {
    SqlServerCatalog::with("create table t (a int, b int)
        create index i on t (b)
        exec sp_addextendedproperty N'MS_Description', N'x', N'SCHEMA', N'dbo', N'TABLE', N't', N'INDEX', N'i'", function (Connection $connection): void {
        expect(SqlServerCatalog::problemKeys($connection))->toBe([])
            ->and(array_column((new TableListing($connection))->columns('t'), 'name'))->toBe(['a', 'b']);
    });
});

it('does not read a migrations table that only another schema has', function () {
    SqlServerCatalog::with('create schema other
        GO
        create table other.migrations (id int identity primary key, migration nvarchar(255) not null, batch int not null)
        GO
        insert into other.migrations (migration, batch) values (N\'elsewhere\', 1)', function (Connection $connection): void {
        $database = (new SchemaReader)->read($connection, new SqlServerInspector, 'migrations');

        expect($database->migrations)->toBe([])
            ->and(array_map(fn (Problem $problem): string => $problem->key(), $database->problems))->toBe(['table:other.migrations']);
    });
});

it('names the views of other schemas, which "ignore" can list, and no other object of theirs', function () {
    SqlServerCatalog::with('create schema other
        GO
        create view other.v as select 1 as a
        GO
        create view other.tools as select 1 as a
        GO
        create procedure other.p as select 1
        GO
        create function other.f() returns int as begin return 1 end
        GO
        exec sp_addextendedproperty N\'microsoft_database_tools_support\', 1, N\'SCHEMA\', N\'other\', N\'VIEW\', N\'tools\'', function (Connection $connection): void {
        // The schema holds no table.
        $database = (new SchemaReader)->read($connection, new SqlServerInspector, 'migrations');
        $translate = fn (Ignore $ignore): array => array_map(
            fn (Problem $problem): array => [$problem->key(), $problem->reason],
            (new Translator)->translate($database, new FakeTypeMap($connection), $ignore, 'sqlsrv')->problems,
        );

        expect($translate(new Ignore([])))->toBe([['view:other.v', 'is in another schema']])
            ->and($translate(new Ignore(['view:other.v'])))->toBe([]);
    });
});

it('leaves out a foreign key into another schema, and names it', function () {
    SqlServerCatalog::with('create schema other
        GO
        create table other.p (id int primary key)
        create table p (id int primary key)
        create table t (p int constraint k references other.p)', function (Connection $connection): void {
        $database = (new SchemaReader)->read($connection, new SqlServerInspector, 'migrations');

        expect(array_map(fn (Problem $problem): array => [$problem->key(), $problem->reason], $database->problems))->toBe([
            ['table:other.p', 'is in another schema'],
            ['foreign:t.k', 'references a table in another schema'],
        ])->and($database->tables[1]->foreignKeys)->toBe([]);
    });
});

// The default collation of a server ignores case.
it('reads all of a table under a prefix and a migrations table spelt otherwise', function () {
    SqlServerCatalog::with('create schema other
        GO
        create table other.pre_migrations (id int identity primary key, migration nvarchar(255) not null, batch int not null)
        create table pre_p (id int identity primary key)
        create table pre_t (p int default 1 constraint k references pre_p)', function (Connection $connection): void {
        $connection->setTablePrefix('PRE_');
        $database = (new SchemaReader)->read($connection, new SqlServerInspector, 'Other.Migrations');

        expect($database->problems)->toBe([])
            ->and(array_column($database->tables, 'name'))->toBe(['p', 't'])
            ->and($database->tables[1]->columns[0]->default)->toBe('1')
            ->and($database->tables[1]->foreignKeys[0]->table)->toBe('p')
            ->and($database->tables[0]->indexes[0]->kind)->toBe('primary');
    });
});

it('reads a database at compatibility level 100, where Laravel cannot list indexes and keys', function () {
    SqlServerCatalog::with('select 1', function (Connection $connection): void {
        builderTables($connection);
        $connection->unprepared('alter database current set compatibility_level = 100');
        $database = (new SchemaReader)->read($connection, new SqlServerInspector, 'migrations');

        expect($database->problems)->toBe([])
            ->and(array_column($database->tables, 'name'))->toBe(['posts', 'users'])
            ->and($database->tables[1]->indexes)->toHaveCount(4)
            ->and($database->tables[0]->foreignKeys)->toHaveCount(2);
    });
});

it('reads only the tables of the prefix, and reports objects of any name', function () {
    SqlServerCatalog::with('create table pre_t (a int check (a > 0))
        create table other (a int check (a > 0))
        GO
        create trigger o on other after insert as select 1
        GO
        create view v as select 1 as a', function (Connection $connection): void {
        $connection->setTablePrefix('pre_');

        expect(SqlServerCatalog::problemKeys($connection))->toBe(['check:t.1', 'view:v'])
            ->and(array_keys((new SqlServerInspector)->columnFacts($connection)))->toBe(['t']);
    });
});

it('names tables in other schemas', function () {
    SqlServerCatalog::with('create schema other
        GO
        create table other.posts (id int)
        create table mine (id int)', function (Connection $connection): void {
        $database = (new SchemaReader)->read($connection, new SqlServerInspector, 'migrations');

        expect(array_map(fn (Problem $problem): array => [$problem->key(), $problem->reason], $database->problems))
            ->toBe([['table:other.posts', 'is in another schema']])
            ->and(array_column($database->tables, 'name'))->toBe(['mine']);
    });
});

it('reads the same whatever PDO is told to do with rows', function () {
    $options = [PDO::ATTR_CASE => PDO::CASE_UPPER, PDO::ATTR_ORACLE_NULLS => PDO::NULL_EMPTY_STRING, PDO::ATTR_STRINGIFY_FETCHES => true];
    $read = [];

    foreach ([[], ['options' => $options]] as $settings) {
        SqlServerCatalog::with('select 1', function (Connection $connection) use (&$read): void {
            builderTables($connection);
            $connection->statement('create table odd (a int check (a > 0))');
            $database = (new SchemaReader)->read($connection, new SqlServerInspector, 'migrations');
            $read[] = [$database->tables, array_map(fn (Problem $problem): string => $problem->key(), $database->problems)];
        }, $settings);
    }

    // The names of the foreign keys are the server's own, and random only where unnamed.
    expect($read[1])->toEqual($read[0])
        ->and($read[0][1])->toBe(['check:odd.1']);
});

it('sends as many queries for many tables as for one', function () {
    $sent = [];

    foreach ([1, 12] as $tables) {
        SqlServerCatalog::with('select 1', function (Connection $connection) use ($tables, &$sent): void {
            foreach (range(1, $tables) as $i) {
                $connection->statement("create table t{$i} (id int identity primary key, a nvarchar(255) default N'é' check (a in (N'é')), "
                    .'b as (isnull(id, 0)) persisted not null, c int index ix)');
            }

            $count = 0;
            $connection->listen(function (QueryExecuted $query) use (&$count): void {
                $count++;
            });
            $database = (new SchemaReader)->read($connection, new SqlServerInspector, 'migrations');

            expect($database->tables)->toHaveCount($tables)
                ->and($database->problems)->toBe([]);
            $sent[] = $count;
        });
    }

    expect($sent[1])->toBe($sent[0]);
});

it('knows every column of the catalog views it reads', function (string $view, string $constant) {
    SqlServerCatalog::with('select 1', function (Connection $connection) use ($view, $constant): void {
        $known = (new ReflectionClassConstant(SqlServerInspector::class, $constant))->getValue();
        $columns = array_column($connection->select('select name from sys.all_columns where object_id = object_id(?)', [$view]), 'name');

        expect(array_diff(array_filter($columns, is_string(...)), array_keys((array) $known)))->toBe([]);
    });
})->with([['sys.tables', 'TABLE_COLUMNS'], ['sys.columns', 'COLUMN_COLUMNS'], ['sys.indexes', 'INDEX_COLUMNS']]);

it('reports a column of a newer server where it holds more than nothing', function () {
    $departures = new ReflectionMethod(SqlServerInspector::class, 'departures');
    $known = ['name' => null, 'fill_factor' => ['0', 'has a fill factor']];
    $row = ['name' => 't', 'fill_factor' => '0', 'phema_ours' => 'x', 'later_off' => '0', 'later_empty' => '', 'later_null' => null, 'later_on' => '1'];

    expect($departures->invoke(new SqlServerInspector, $row, $known))
        ->toBe(['later_on' => 'has later_on set to 1, which Phema does not know']);
});
