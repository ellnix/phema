<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Processors\SQLiteProcessor;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\MySqlBuilder;
use Illuminate\Database\Schema\PostgresBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Model\Database;
use Phema\Model\Problem;
use Phema\Model\Table;
use Phema\Read\SchemaReader;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\FakeInspector;
use Phema\Tests\Support\Make;
use Phema\Tests\Support\TestDatabase;

/**
 * @param  Closure(Connection): void  $test
 * @param  array<string, mixed>  $config
 */
function onFreshDatabase(string $engine, Closure $test, array $config = []): void
{
    $database = TestDatabase::fresh($engine);

    try {
        foreach ($config as $key => $value) {
            config(["database.connections.{$database->connection}.{$key}" => $value]);
        }

        DB::purge($database->connection);
        $test(DB::connection($database->connection));
    } finally {
        TestDatabase::dropAll([$database]);
    }
}

function tableNamed(Database $database, string $name): Table
{
    foreach ($database->tables as $table) {
        if ($table->name === $name) {
            return $table;
        }
    }

    throw new RuntimeException("No table [{$name}].");
}

/**
 * @return list<string>
 */
function tableNames(Database $database): array
{
    $names = array_map(fn (Table $table): string => $table->name, $database->tables);
    sort($names);

    return $names;
}

/**
 * @return list<string>
 */
function problemKeys(Database $database): array
{
    $keys = array_map(fn (Problem $problem): string => $problem->key(), $database->problems);
    sort($keys);

    return $keys;
}

function createMigrationsTable(Connection $connection, string $name = 'migrations'): void
{
    $connection->getSchemaBuilder()->create($name, function (Blueprint $table): void {
        $table->increments('id');
        $table->string('migration');
        $table->integer('batch');
    });
    $connection->table($name)->insert([
        ['migration' => '2024_01_02_000000_second', 'batch' => 1],
        ['migration' => '2023_01_01_000000_later', 'batch' => 2],
        ['migration' => '2024_01_01_000000_first', 'batch' => 1],
    ]);
}

/**
 * The default facts that any real inspector has to give, here with Laravel's SQL as the value.
 *
 * @return array<string, array<string, array{default: ?string, defaultIsExpression: bool}>>
 */
function defaultFacts(Connection $connection, string ...$tables): array
{
    $facts = [];

    foreach ($tables as $table) {
        foreach ($connection->getSchemaBuilder()->getColumns($table) as $column) {
            if (is_string($column['default'])) {
                $facts[$table][$column['name']] = ['default' => $column['default'], 'defaultIsExpression' => false];
            }
        }
    }

    return $facts;
}

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');

foreach ($plan->run as $engine) {
    it("reads tables, columns, foreign keys and migrations on {$engine}", function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            $schema = Schema::connection($connection->getName());
            $schema->create('users', function (Blueprint $table): void {
                $table->bigIncrements('id');
            });
            $schema->create('posts', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('title', 100)->default('untitled');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            });
            createMigrationsTable($connection);
            $index = Make::index('primary', ['id'], 'primary');
            $facts = defaultFacts($connection, 'users', 'posts');
            $facts['posts']['title'] = ['default' => 'untitled', 'defaultIsExpression' => false];

            $database = (new SchemaReader)->read($connection, new FakeInspector(indexes: ['posts' => [$index]], columnFacts: $facts), 'migrations');

            $posts = tableNamed($database, 'posts');
            [$id, $userId, $title] = $posts->columns;
            [$key] = $posts->foreignKeys;

            expect(tableNames($database))->toBe(['posts', 'users'])
                ->and($database->migrations)->toEqualCanonicalizing([
                    '2023_01_01_000000_later', '2024_01_01_000000_first', '2024_01_02_000000_second',
                ])
                ->and($database->problems)->toBe([])
                ->and($database->unprefixedTables)->toBe(0)
                ->and($posts->indexes)->toBe([$index])
                ->and($posts->comment)->toBeNull()
                ->and($id->autoIncrement)->toBeTrue()
                ->and($userId->nullable)->toBeTrue()
                ->and($userId->autoIncrement)->toBeFalse()
                ->and($title->name)->toBe('title')
                ->and($title->nullable)->toBeFalse()
                ->and($title->type)->toContain('char')
                ->and($title->default)->toBe('untitled')
                ->and($key->columns)->toBe(['user_id'])
                ->and($key->table)->toBe('users')
                ->and($key->references)->toBe(['id'])
                ->and($key->onDelete)->toBe('cascade')
                // A MariaDB server says "restrict" for no action; correcting that is the inspector's job.
                ->and($key->onUpdate)->toBe($connection->getDriverName() === 'mariadb' ? 'restrict' : null);
        });
    });

    it("lets the inspector's facts replace what Laravel reports, also with null, on {$engine}", function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            $schema = Schema::connection($connection->getName());
            $schema->create('users', function (Blueprint $table): void {
                $table->integer('id')->primary();
            });
            $schema->create('posts', function (Blueprint $table): void {
                $table->integer('user_id')->default(5);
                $table->foreign('user_id', 'fk_user')->references('id')->on('users')->onDelete('cascade');
            });
            // SQLite keeps no names, so it has no facts about keys.
            $name = $connection->getDriverName() === 'sqlite' ? null : 'fk_user';
            $inspector = new FakeInspector(
                columnFacts: ['posts' => ['user_id' => [
                    'type' => 'json', 'default' => null, 'defaultIsExpression' => true, 'autoIncrement' => true,
                    'generated' => 'x', 'stored' => true, 'identity' => 'always', 'collation' => 'c', 'srid' => 4326,
                    'onUpdate' => 'now()', 'invisible' => true, 'enum' => ['a'],
                ]]],
                foreignKeyFacts: $name === null ? [] : ['posts' => [$name => [
                    'onDelete' => null, 'onUpdate' => 'no action', 'deferrable' => 'deferred', 'notValid' => true,
                ]]],
                tableFacts: ['posts' => ['comment' => 'Fact', 'engine' => 'E', 'collation' => null]],
            );

            $posts = tableNamed((new SchemaReader)->read($connection, $inspector, 'migrations'), 'posts');

            expect($posts->columns[0])->toEqual(Make::column(
                'user_id', 'json', default: null, defaultIsExpression: true, autoIncrement: true, identity: 'always',
                collation: 'c', generated: 'x', stored: true, onUpdate: 'now()', invisible: true, srid: 4326, enum: ['a'],
            ))
                ->and([$posts->comment, $posts->engine, $posts->collation])->toBe(['Fact', 'E', null])
                ->and($posts->foreignKeys[0])->toEqual($name === null
                    ? Make::foreignKey(null, table: 'users', onDelete: 'cascade')
                    : Make::foreignKey($name, onUpdate: 'no action', deferrable: 'deferred', notValid: true));
        });
    });

    it("skips unprefixed tables and reports keys to them on {$engine}", function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            $name = (string) $connection->getName();
            $connection->statement('create table other (id integer primary key)');
            $connection->statement('create table outsider (id integer primary key)');
            $schema = Schema::connection($name);
            $schema->create('posts', function (Blueprint $table): void {
                $table->integer('other_id');
            });
            $connection->statement('create table app_comments (other_id integer, constraint fk_other foreign key (other_id) references other (id))');
            createMigrationsTable($connection);

            $database = (new SchemaReader)->read($connection, new FakeInspector(columnFacts: defaultFacts($connection, 'posts', 'comments'), problems: [
                new Problem('index', 'migrations', 'x', 'x'),
                new Problem('table', null, 'migrations', 'x'),
                new Problem('view', null, 'migrations', 'x'),
                new Problem('primary', null, 'migrations', 'x'),
                new Problem('index', 'posts', 'x', 'x'),
            ]), 'migrations');

            $key = $connection->getDriverName() === 'sqlite'
                ? 'foreign:comments.other_id>main.other.id'
                : 'foreign:comments.fk_other';

            expect(tableNames($database))->toBe(['comments', 'posts'])
                ->and($database->unprefixedTables)->toBe(2)
                ->and($database->migrations)->toHaveCount(3)
                ->and(tableNamed($database, 'comments')->foreignKeys)->toBe([])
                ->and(problemKeys($database))->toBe([$key, 'index:posts.x', 'view:migrations']);
        }, ['prefix' => 'app_']);
    });
}

foreach ($plan->skip as $engine => $reason) {
    it("reads a database on {$engine}")->skip($reason);
}

foreach (Engines::only('mysql', 'mariadb')->run as $engine) {
    it("reports a key into another database on {$engine}", function () use ($engine) {
        $other = TestDatabase::fresh($engine, 'b');

        try {
            onFreshDatabase($engine, function (Connection $connection) use ($other): void {
                $connection->statement("create table `{$other->name}`.users (id int primary key)");
                $connection->statement("create table posts (user_id int, constraint fk_far foreign key (user_id) references `{$other->name}`.users (id))");

                $database = (new SchemaReader)->read($connection, new FakeInspector(columnFacts: defaultFacts($connection, 'posts')), 'migrations');

                expect(tableNames($database))->toBe(['posts'])
                    ->and(tableNamed($database, 'posts')->foreignKeys)->toBe([])
                    ->and(problemKeys($database))->toBe(['foreign:posts.fk_far'])
                    ->and($database->unprefixedTables)->toBe(0);
            });
        } finally {
            TestDatabase::dropAll([$other]);
        }
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    it('reads the current schema and reports the rest of the search path', function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            $connection->statement('create schema app');
            $connection->statement('create schema extra');
            $connection->statement('create schema unsearched');
            $connection->statement('create table app.users (id int primary key)');
            $connection->statement('create table extra.things (id int primary key)');
            $connection->statement('create table extra.migrations (id int primary key)');
            $connection->statement('create table unsearched.hidden (id int)');
            $connection->statement('create table app.posts (user_id int, constraint fk_near foreign key (user_id) references app.users (id), constraint fk_far foreign key (user_id) references extra.things (id))');
            createMigrationsTable($connection);

            $database = (new SchemaReader)->read($connection, new FakeInspector, 'migrations');

            expect(tableNames($database))->toBe(['posts', 'users'])
                ->and($database->migrations)->toHaveCount(3)
                ->and(array_column(tableNamed($database, 'posts')->foreignKeys, 'name'))->toBe(['fk_near'])
                ->and(problemKeys($database))->toBe(['foreign:posts.fk_far', 'table:extra.migrations', 'table:extra.things']);
            // The first entry names no schema, which Laravel would still take as the current one.
        }, ['search_path' => '"$user", app, extra']);
    });

    it('does not report the configured migrations table of another schema', function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            $connection->statement('create schema extra');
            createMigrationsTable($connection, 'extra.migrations');

            $database = (new SchemaReader)->read($connection, new FakeInspector, 'extra.migrations');

            expect($database->problems)->toBe([])
                ->and($database->migrations)->toHaveCount(3);
        }, ['search_path' => 'public, extra']);
    });

    // Laravel releases before the latest 12.x list extension tables; newer ones filter them themselves.
    it('skips extension tables that Laravel lists, in any schema of the search path', function (string $schema) use ($engine) {
        onFreshDatabase($engine, function (Connection $connection) use ($schema): void {
            $connection->statement('create schema if not exists extra');
            $connection->statement("create extension postgis schema {$schema}");
            $listing = new class($connection->getPdo(), $connection->getDatabaseName(), '', (array) $connection->getConfig()) extends PostgresConnection
            {
                public function getSchemaBuilder(): PostgresBuilder
                {
                    $this->useDefaultSchemaGrammar();

                    return new class($this) extends PostgresBuilder
                    {
                        public function getTables($schema = null)
                        {
                            $tables = array_filter(parent::getTables($schema), fn (array $table): bool => $table['name'] !== 'spatial_ref_sys');

                            foreach (['public', 'extra'] as $owner) {
                                $exists = $this->connection->scalar('select to_regclass(?) is not null', ["{$owner}.spatial_ref_sys"]);

                                if ($exists && in_array($owner, (array) $schema, true)) {
                                    $tables[] = [
                                        'name' => 'spatial_ref_sys', 'schema' => $owner, 'schema_qualified_name' => "{$owner}.spatial_ref_sys",
                                        'size' => null, 'comment' => null, 'collation' => null, 'engine' => null,
                                    ];
                                }
                            }

                            return array_values($tables);
                        }
                    };
                }
            };

            $database = (new SchemaReader)->read($listing, new FakeInspector, 'migrations');

            expect($database->tables)->toBe([])
                ->and($database->problems)->toBe([]);
        }, ['search_path' => 'public, extra']);
    })->with(['public', 'extra']);

    it('stops when there is no current schema', function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            expect(fn () => (new SchemaReader)->read($connection, new FakeInspector, 'migrations'))
                ->toThrow(RuntimeException::class, 'no current schema');
        }, ['search_path' => 'nowhere']);
    });
}

it('takes the primary key where SQLite references a table without columns', function () {
    onFreshDatabase('sqlite', function (Connection $connection): void {
        $connection->statement('create table users (id integer primary key)');
        $connection->statement('create table bare (id integer)');
        $connection->statement('create table posts (user_id integer references users, a integer references bare, b integer references bare)');

        $inspector = new FakeInspector(indexes: ['users' => [Make::index('primary', ['id'], 'primary')]]);
        $database = (new SchemaReader)->read($connection, $inspector, 'migrations');

        expect(tableNamed($database, 'posts')->foreignKeys)->toEqual([Make::foreignKey(null)])
            ->and(problemKeys($database))->toBe(['foreign:posts.a>main.bare', 'foreign:posts.b>main.bare']);
    });
});

it('reports a generated column whose expression Laravel cannot read', function () {
    onFreshDatabase('sqlite', function (Connection $connection): void {
        $connection->statement('create table posts (a integer, b integer generated always as (abs(a)) virtual)');
        // Which expressions Laravel can read depends on its version, so this one reads none.
        $connection->setPostProcessor(new class extends SQLiteProcessor
        {
            /** @param string $sql */
            public function processColumns($results, $sql = '')
            {
                return array_map(
                    fn (array $column): array => ['generation' => $column['generation'] === null ? null : ['expression' => null] + $column['generation']] + $column,
                    parent::processColumns($results, $sql),
                );
            }
        });

        $database = (new SchemaReader)->read($connection, new FakeInspector, 'migrations');

        expect(problemKeys($database))->toBe(['column:posts.b'])
            ->and((new SchemaReader)->read($connection, new FakeInspector(columnFacts: ['posts' => ['b' => ['generated' => 'a']]]), 'migrations')->problems)->toBe([]);
    });
});

it('leaves columns of a table whose name Laravel would split unread', function () {
    onFreshDatabase('sqlite', function (Connection $connection): void {
        $connection->statement('create table "a.b.c" (id integer)');

        $database = (new SchemaReader)->read($connection, new FakeInspector, 'migrations');

        expect(tableNames($database))->toBe(['a.b.c'])
            ->and($database->tables[0]->columns)->toBe([])
            ->and($database->migrations)->toBe([]);
    });
});

foreach (Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv')->run as $engine) {
    it("does not read a table whose name Laravel puts into a query unescaped on {$engine}", function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            $quote = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true) ? '`' : '"';
            $connection->statement("create table {$quote}we'ird{$quote} (id integer)");
            $expected = ["we'ird"];

            if ($quote === '`') {
                // In a quoted string MySQL reads "back\slash" as "backslash".
                $connection->statement('create table `back\slash` (id integer)');
                $connection->statement('create table `backslash` (other integer)');
                $expected = ['back\slash', 'backslash', "we'ird"];
            }

            $database = (new SchemaReader)->read($connection, new FakeInspector(columnFacts: $quote === '`' ? defaultFacts($connection, 'backslash') : []), 'migrations');

            expect(tableNames($database))->toBe($expected)
                ->and(tableNamed($database, "we'ird")->columns)->toBe([]);

            if ($quote === '`') {
                expect(tableNamed($database, 'back\slash')->columns)->toBe([]);
            }
        });
    });

    it("throws for an inspector finding about something that was not read on {$engine}", function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            $connection->statement('create table q (id integer not null)');
            $read = fn (FakeInspector $inspector): Database => (new SchemaReader)->read($connection, $inspector, 'migrations');
            $index = Make::index();

            expect(fn () => $read(new FakeInspector(indexes: ['Q' => [$index]])))->toThrow(LogicException::class, 'Inspector::indexes()')
                ->and(fn () => $read(new FakeInspector(tableFacts: ['other' => []])))->toThrow(LogicException::class, 'Inspector::tableFacts()')
                ->and(fn () => $read(new FakeInspector(columnFacts: ['other' => []])))->toThrow(LogicException::class, 'Inspector::columnFacts()')
                ->and(fn () => $read(new FakeInspector(columnFacts: ['q' => ['ID' => []]])))->toThrow(LogicException::class, '[q.ID]')
                ->and(fn () => $read(new FakeInspector(foreignKeyFacts: ['q' => ['nope' => []]])))->toThrow(LogicException::class, '[q.nope]');

            createMigrationsTable($connection);

            expect($read(new FakeInspector(
                indexes: ['migrations' => [$index]],
                columnFacts: ['migrations' => ['id' => []]] + defaultFacts($connection, 'q'),
            ))->tables)->toHaveCount(1);
        });
    });

    it("insists on the default of a column that has one on {$engine}", function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            $connection->statement('create table q (a integer default 1)');

            expect(fn () => (new SchemaReader)->read($connection, new FakeInspector, 'migrations'))
                ->toThrow(LogicException::class, 'lacks the default of [q.a]')
                ->and(fn () => (new SchemaReader)->read($connection, new FakeInspector(columnFacts: ['q' => ['a' => ['default' => '1']]]), 'migrations'))
                ->toThrow(LogicException::class, 'lacks the default of [q.a]');
        });
    });

    it("leaves a configured migrations table out, also with its schema, on {$engine}", function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            createMigrationsTable($connection);
            $schema = match ($connection->getDriverName()) {
                'sqlite' => 'main',
                'pgsql' => 'public',
                'sqlsrv' => 'dbo',
                default => $connection->getDatabaseName(),
            };

            $database = (new SchemaReader)->read($connection, new FakeInspector(columnFacts: defaultFacts($connection, 'migrations')), "{$schema}.migrations");

            expect($database->tables)->toBe([])
                ->and($database->migrations)->toHaveCount(3);
        });
    });

    it("drops the primary key problem of the migrations table on {$engine}", function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            createMigrationsTable($connection);
            $inspector = new FakeInspector(problems: [new Problem('primary', null, 'migrations', 'x')]);

            expect((new SchemaReader)->read($connection, $inspector, 'migrations')->problems)->toBe([]);
        });
    });

    if ($engine !== 'sqlite') {
        continue;
    }

    it('reports references without columns that do not fit the primary key', function () {
        onFreshDatabase('sqlite', function (Connection $connection): void {
            $connection->statement('create table pair (a integer, b integer, primary key (a, b))');
            $connection->statement('create table q (x integer references pair, y integer references pair)');
            $connection->statement('create table twice (x integer references pair, foreign key (x) references pair)');
            $inspector = new FakeInspector(indexes: ['pair' => [Make::index('primary', ['a', 'b'], 'primary')]]);

            expect(problemKeys((new SchemaReader)->read($connection, $inspector, 'migrations')))->toBe([
                'foreign:q.x>main.pair', 'foreign:q.y>main.pair', 'foreign:twice.x>main.pair', 'foreign:twice.x>main.pair#2',
            ]);
        });
    });
}

it('resolves names that SQLite keeps as written in references', function () {
    onFreshDatabase('sqlite', function (Connection $connection): void {
        $connection->statement('create table users (id integer primary key)');
        $connection->statement('create table posts (user_id integer references Users(ID), other integer references USERS, foreign key (USER_ID) references uSers (Id) on delete cascade)');
        $inspector = new FakeInspector(indexes: ['users' => [Make::index('primary', ['id'], 'primary')]]);

        $database = (new SchemaReader)->read($connection, $inspector, 'migrations');
        $keys = tableNamed($database, 'posts')->foreignKeys;

        expect($database->problems)->toBe([])
            ->and($keys)->toHaveCount(3)
            ->and(array_unique(array_column($keys, 'table')))->toBe(['users'])
            ->and(array_unique(array_merge(...array_column($keys, 'references'))))->toBe(['id'])
            ->and(array_merge(...array_column($keys, 'columns')))->toEqualCanonicalizing(['user_id', 'user_id', 'other']);
    });
});

foreach (Engines::only('mysql', 'mariadb')->run as $engine) {
    it("takes comments, engine, collations and storage from Laravel on {$engine}", function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            $connection->statement(
                "create table q (a varchar(10) collate latin1_bin not null comment 'About a', b int as (1) stored) "
                ."engine=MyISAM default charset=latin1 collate=latin1_bin comment='About q'"
            );

            $table = (new SchemaReader)->read($connection, new FakeInspector(columnFacts: defaultFacts($connection, 'q')), 'migrations')->tables[0];
            [$a, $b] = $table->columns;

            expect([$table->comment, $table->engine, $table->collation])->toBe(['About q', 'MyISAM', 'latin1_bin'])
                ->and([$a->comment, $a->collation])->toBe(['About a', 'latin1_bin'])
                ->and($b->stored)->toBeTrue();
        });
    });

    it("reports a generated column whose storage Laravel cannot tell on {$engine}", function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            $connection->statement('create table q (a int not null, b int generated always as (a) stored invisible)');
            $facts = defaultFacts($connection, 'q');

            expect(problemKeys((new SchemaReader)->read($connection, new FakeInspector(columnFacts: $facts), 'migrations')))
                ->toBe(['column:q.b']);

            $facts['q']['b']['stored'] = true;
            $database = (new SchemaReader)->read($connection, new FakeInspector(columnFacts: $facts), 'migrations');

            expect($database->problems)->toBe([])
                ->and($database->tables[0]->columns[1]->stored)->toBeTrue();
        });
    });

    it("compares the schema of a referenced table with the server's spelling on {$engine}", function () use ($engine) {
        onFreshDatabase($engine, function (Connection $connection): void {
            $connection->statement('create table users (id int not null primary key)');
            $connection->statement('create table posts (user_id int not null, constraint fk foreign key (user_id) references users (id))');
            // With lower_case_table_names, the configured name differs in case from the one reported.
            $misspelled = new class($connection->getPdo(), $connection->getDatabaseName(), '', (array) $connection->getConfig()) extends MySqlConnection
            {
                public function getSchemaBuilder(): MySqlBuilder
                {
                    $this->useDefaultSchemaGrammar();

                    return new class($this) extends MySqlBuilder
                    {
                        public function getCurrentSchemaName(): string
                        {
                            return strtoupper($this->connection->getDatabaseName());
                        }

                        public function getTables($schema = null)
                        {
                            return parent::getTables($this->connection->getDatabaseName());
                        }
                    };
                }
            };

            $database = (new SchemaReader)->read($misspelled, new FakeInspector, 'migrations');

            expect($database->problems)->toBe([]);
        });
    });
}
