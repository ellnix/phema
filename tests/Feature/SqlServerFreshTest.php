<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Phema\Testing\PrepareTestDatabase;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SetupApp;
use Phema\Tests\Support\SqlServer;
use Phema\Tests\Support\TestDatabase;

/*
 * On SQL Server phema:setup:fresh wipes and loads in one transaction.
 */

$plan = Engines::only('sqlsrv');

/** A schema file with the given code as its definition(), written as a dump writes one. */
function freshFile(SetupApp $app, string $body): void
{
    config(['phema.schema_file' => $app->file('fresh.php', <<<PHP
        <?php

        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\DB;
        use Illuminate\Support\Facades\Schema;
        use Phema\PhemaSchema;

        return new class extends PhemaSchema
        {
            public function definition(): void
            {
                {$body}
            }

            public function migrations(): array
            {
                return ['2024_01_01_000000_loaded'];
            }
        };
        PHP)]);
}

/** Two tables with rows, a key between them, a view and a recorded migration. */
function oldTables(TestDatabase $database): void
{
    $connection = DB::connection($database->connection);
    Artisan::call('migrate:install', ['--database' => $database->connection]);
    $connection->table('migrations')->insert(['migration' => 'old_one', 'batch' => 1]);
    SqlServer::run($connection, 'create table owners (id int primary key, name nvarchar(20) not null)');
    SqlServer::run($connection, 'create table pets (id int primary key, owner_id int not null constraint pets_owner foreign key references owners (id))');
    SqlServer::run($connection, "insert into owners values (1, N'Ada')");
    SqlServer::run($connection, 'insert into pets values (2, 1)');
    SqlServer::run($connection, 'create view owner_names as select name from dbo.owners');
}

/** What oldTables() made is all there, and the migrations recorded are the same. */
function expectUntouched(TestDatabase $database): void
{
    $connection = DB::connection($database->connection);

    expect($connection->table('owners')->pluck('name')->all())->toBe(['Ada'])
        ->and($connection->table('pets')->count())->toBe(1)
        ->and($connection->table('owner_names')->count())->toBe(1)
        ->and($connection->scalar("select count(*) from sys.foreign_keys where name = 'pets_owner'"))->toEqual(1)
        ->and($connection->table('migrations')->pluck('migration')->all())->toBe(['old_one']);
}

/** @return list<string> */
function tablesAfterFresh(TestDatabase $database): array
{
    $names = array_column(SetupApp::schema($database)->getTables(), 'name');
    sort($names);

    return $names;
}

/**
 * @param  array<string, mixed>  $options
 * @return array{int, string}
 */
function freshRun(TestDatabase|string $database, array $options = []): array
{
    $name = $database instanceof TestDatabase ? $database->connection : $database;
    $exit = Artisan::call('phema:setup:fresh', ['--database' => $name] + $options);

    return [$exit, Artisan::output()];
}

foreach ($plan->run as $engine) {
    test("{$engine}: a success commits, views staying or going as asked", function (string $collation) {
        SetupApp::run('sqlsrv', function (SetupApp $app) use ($collation): void {
            $database = $collation === '' ? $app->database() : SqlServer::collated($collation);

            try {
                oldTables($database);
                SqlServer::run(DB::connection($database->connection), 'create table [odd]]name] (id int)');
                // Which Laravel does not list.
                SqlServer::run(DB::connection($database->connection), 'create table sysdiagrams (id int)');
                SqlServer::run(DB::connection($database->connection), 'create schema other');
                SqlServer::run(DB::connection($database->connection), 'create table other.thing (id int)');

                [$exit, $output] = freshRun($database);

                expect($exit)->toBe(0)
                    ->and($output)->toContain('every table in every schema')
                    ->and(str_contains($output, 'changed by hand'))->toBeFalse()
                    ->and(tablesAfterFresh($database))->toBe(['later', 'load_children', 'load_parents', 'migrations'])
                    ->and(SetupApp::schema($database)->getViews())->toHaveCount(1)
                    ->and(array_keys(SetupApp::batches($database)))->toContain(SetupApp::PENDING)
                    ->and(SetupApp::schema($database)->hasTable('sysdiagrams'))->toBeFalse();

                // Bound to one another and to a table, so the order matters.
                $connection = DB::connection($database->connection);
                SqlServer::run($connection, 'create view one with schemabinding as select id from dbo.load_parents');
                SqlServer::run($connection, 'create view two with schemabinding as select id from dbo.one');

                expect(freshRun($database, ['--drop-views' => true])[0])->toBe(0)
                    ->and(SetupApp::schema($database)->getViews())->toBe([]);
            } finally {
                $database->drop();
            }
        });
    })->with(['the server default' => '', 'case-sensitive' => 'Latin1_General_CS_AS', 'binary' => 'Latin1_General_BIN2']);

    test("{$engine}: a wipe that cannot be done drops nothing", function () {
        SetupApp::run('sqlsrv', function (SetupApp $app): void {
            $database = $app->database();
            oldTables($database);
            SqlServer::run(DB::connection($database->connection), 'create view bound with schemabinding as select name from dbo.owners');

            [$exit, $output] = freshRun($database);

            expect($exit)->toBe(1)
                ->and($output)->toContain("DROP TABLE 'dbo.owners'")->toContain('Nothing was dropped.')
                ->and(str_contains($output, 'stayed'))->toBeFalse();
            expectUntouched($database);
        });
    });

    test("{$engine}: a DDL trigger that rolls back the wipe leaves everything", function () {
        SetupApp::run('sqlsrv', function (SetupApp $app): void {
            $database = $app->database();
            oldTables($database);
            SqlServer::run(DB::connection($database->connection), 'create trigger keep_tables on database for drop_table as rollback');

            [$exit, $output] = freshRun($database, ['--drop-views' => true]);

            expect($exit)->toBe(1)->and($output)->toContain('Nothing was dropped.')
                ->and(DB::connection($database->connection)->transactionLevel())->toBe(0);
            expectUntouched($database);
        });
    });

    test("{$engine}: a temporal table is wiped, and stays whole when the load fails", function () {
        SetupApp::run('sqlsrv', function (SetupApp $app): void {
            $database = $app->database();
            $connection = DB::connection($database->connection);
            SqlServer::run($connection, 'create table history_of (id int primary key, a datetime2 generated always as row start, b datetime2 generated always as row end, period for system_time (a, b)) with (system_versioning = on (history_table = dbo.history_kept))');
            SqlServer::run($connection, 'insert into history_of (id) values (1)');
            SqlServer::run($connection, 'update history_of set id = 2');
            freshFile($app, "throw new LogicException('not today');\n// by hand");

            [$exit, $output] = freshRun($database);

            expect($exit)->toBe(1)
                ->and($output)->toContain('not today')->toContain('Nothing was dropped.')
                ->and($connection->scalar("select temporal_type from sys.tables where name = 'history_of'"))->toEqual(2)
                ->and($connection->table('history_kept')->count())->toBe(1);

            config(['phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php']);

            expect(freshRun($database)[0])->toBe(0)
                ->and(tablesAfterFresh($database))->toBe(['later', 'load_children', 'load_parents', 'migrations']);
        });
    });

    test("{$engine}: what fails in the load leaves rows, keys and views", function (string $body, string $message) {
        SetupApp::run('sqlsrv', function (SetupApp $app) use ($body, $message): void {
            $database = $app->database();
            oldTables($database);
            freshFile($app, $body);

            [$exit, $output] = freshRun($database, ['--drop-views' => true]);

            expect($exit)->toBe(1)
                ->and($output)->toContain($message)->toContain('Nothing was dropped.')
                ->and(str_contains($output, 'stayed'))->toBeFalse();
            expectUntouched($database);
            expect(tablesAfterFresh($database))->toBe(['migrations', 'owners', 'pets']);
        });
    })->with([
        'a server error in an edited file' => [
            "Schema::create('a', fn (\$table) => \$table->id()); DB::statement('select * from nowhere');",
            'nowhere',
        ],
        'error 1785' => [
            "Schema::create('nodes', function (Blueprint \$table) { \$table->id(); \$table->unsignedBigInteger('parent_id')->nullable(); \$table->foreign(['parent_id'], 'nodes_parent')->references(['id'])->on('nodes')->onDelete('cascade'); });",
            'the other engines do',
        ],
    ]);

    test("{$engine}: error 1785 names the key", function () {
        SetupApp::run('sqlsrv', function (SetupApp $app): void {
            $database = $app->database();
            freshFile($app, "Schema::create('nodes', function (Blueprint \$table) { \$table->id(); \$table->unsignedBigInteger('parent_id')->nullable(); \$table->foreign(['parent_id'], 'nodes_parent')->references(['id'])->on('nodes')->onDelete('set null'); });");

            $exit = Artisan::call('phema:load', ['--database' => $database->connection]);

            expect($exit)->toBe(1)
                ->and(Artisan::output())->toContain('nodes_parent')->toContain('the other engines do');
        });
    });

    test("{$engine}: a prefix that Laravel's own queries cannot carry costs no table", function (string $prefix) {
        SetupApp::run('sqlsrv', function (SetupApp $app) use ($prefix): void {
            $database = $app->database();
            oldTables($database);
            config(["database.connections.{$database->connection}.prefix" => $prefix]);
            DB::purge($database->connection);

            [$exit, $output] = freshRun($database);

            config(["database.connections.{$database->connection}.prefix" => '']);
            DB::purge($database->connection);
            // Where it fails depends on the prefix: some stop before the wipe, some in the load.
            expect($exit)->toBe(1)
                ->and(str_contains($output, 'were dropped'))->toBeFalse();
            expectUntouched($database);
        });
    })->with(['p?:x_', "p':x_", 'a]:x_']);

    test("{$engine}: a transaction the server ended is not taken for the load's", function (string $command, string $break) {
        SetupApp::run('sqlsrv', function (SetupApp $app) use ($command, $break): void {
            $database = $app->database();
            oldTables($database);
            if ($break === 'trigger') {
                SqlServer::run(DB::connection($database->connection), 'create trigger no_synonyms on database for create_synonym as rollback');
            }
            $end = $break === 'trigger'
                ? "try { DB::unprepared('create synonym nobody for dbo.nothing'); } catch (Throwable) {}"
                : "DB::unprepared('set xact_abort on'); try { DB::select('select 1/0 as x'); } catch (Throwable) {}";
            freshFile($app, "{$end} Schema::create('made_after', fn (\$table) => \$table->id());");

            $exit = Artisan::call($command, ['--database' => $database->connection] + ($command === 'phema:load' ? ['--force' => true] : []));
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('SQL Server ended the transaction')
                ->and(str_contains($output, 'Loaded ['))->toBeFalse();
            // No name of the file's migrations reached what was there.
            expectUntouched($database);
            expect(DB::connection($database->connection)->transactionLevel())->toBe(0);

            expect(SetupApp::schema($database)->hasTable('made_after'))->toBeFalse();

            if ($command === 'phema:setup:fresh') {
                expect($output)->toContain('Nothing was dropped.')
                    ->and(str_contains($output, 'stayed: ['))->toBeFalse();
            }
        });
    })->with(['phema:setup:fresh', 'phema:load'])->with(['XACT_ABORT' => 'abort', 'a DDL trigger' => 'trigger']);

    test("{$engine}: a file that ends the transaction and commits is told apart", function (string $end, bool $kept) {
        SetupApp::run('sqlsrv', function (SetupApp $app) use ($end, $kept): void {
            $database = $app->database();
            oldTables($database);
            freshFile($app, "DB::unprepared('{$end}'); DB::unprepared('create table made_after (id int)'); DB::unprepared('commit');");

            [$exit, $output] = freshRun($database);

            expect($exit)->toBe(1)
                ->and($output)->toContain('SQL Server ended the transaction')
                ->and(SetupApp::schema($database)->hasTable('owners'))->toBe($kept)
                ->and(SetupApp::schema($database)->hasTable('made_after'))->toBeTrue()
                ->and(str_contains($output, 'Nothing was dropped.'))->toBe($kept)
                ->and(str_contains($output, 'stayed: [made_after]'))->toBe($kept)
                ->and(str_contains($output, 'the old tables were dropped'))->toBe(! $kept);
        });
    })->with(['after a rollback the old tables stay' => ['rollback', true], 'after a commit they are gone' => ['commit', false]]);

    test("{$engine}: a migrator with a connection of its own is refused, as it would wait for ever", function () {
        SetupApp::run('sqlsrv', function (SetupApp $app): void {
            $database = $app->database();
            oldTables($database);
            config(['database.connections.twin' => config("database.connections.{$database->connection}")]);
            Migrator::resolveConnectionsUsing(fn (): Connection => DB::connection('twin'));

            try {
                [$exit, $output] = freshRun($database);
            } finally {
                (new ReflectionProperty(Migrator::class, 'connectionResolverCallback'))->setValue(null, null);
                DB::purge('twin');
            }

            expect($exit)->toBe(1)->and($output)->toContain('two connections')->toContain('Nothing was dropped.');
            expectUntouched($database);
        });
    });

    test("{$engine}: CASE_UPPER is refused before anything is dropped", function () {
        SetupApp::run('sqlsrv', function (SetupApp $app): void {
            $database = $app->database();
            oldTables($database);
            config(["database.connections.{$database->connection}.options" => [PDO::ATTR_CASE => PDO::CASE_UPPER]]);
            DB::purge($database->connection);

            [$exit, $output] = freshRun($database);

            expect(fn () => app(PrepareTestDatabase::class)->from(['--database' => $database->connection]))
                ->toThrow(RuntimeException::class, 'PDO::CASE_UPPER');
            config(["database.connections.{$database->connection}.options" => []]);
            DB::purge($database->connection);
            expect($exit)->toBe(1)
                ->and($output)->toContain('PDO::ATTR_CASE')->toContain('Nothing was dropped.');
            expectUntouched($database);
        });
    });

    test("{$engine}: what is refused is refused before the scope and the question", function () {
        SetupApp::run('sqlsrv', function (SetupApp $app): void {
            config(['database.connections.system' => Engines::connectionConfig('sqlsrv', 'tempdb')]);

            [$exit, $output] = freshRun('system');

            expect($exit)->toBe(1)
                ->and($output)->toContain('system database [tempdb]')
                ->and(str_contains($output, 'This will drop'))->toBeFalse();
            DB::purge('system');
        });
    });

    test("{$engine}: a transaction of the caller's is not committed half done", function () {
        SetupApp::run('sqlsrv', function (SetupApp $app): void {
            $database = $app->database();
            oldTables($database);
            DB::connection($database->connection)->beginTransaction();

            [$exit, $output] = freshRun($database);

            DB::connection($database->connection)->rollBack(0);
            expect($exit)->toBe(1)->and($output)->toContain('A transaction is open');
            expectUntouched($database);
        });
    });

    test("{$engine}: memory-optimised tables are refused before anything is dropped", function () {
        SetupApp::run('sqlsrv', function (SetupApp $app): void {
            $database = $app->database();
            oldTables($database);
            $master = SqlServer::master();
            SqlServer::run($master, "alter database [{$database->name}] add filegroup memory contains memory_optimized_data");
            SqlServer::run($master, "alter database [{$database->name}] add file (name = 'memory', filename = '/var/opt/mssql/data/{$database->name}_memory') to filegroup memory");
            SqlServer::run(DB::connection($database->connection), 'create table fast (id int not null primary key nonclustered) with (memory_optimized = on, durability = schema_only)');

            [$exit, $output] = freshRun($database);

            expect($exit)->toBe(1)
                ->and($output)->toContain('memory-optimised tables [[dbo].[fast]]')->toContain('Nothing was dropped.')
                ->and(str_contains($output, 'This will drop'))->toBeFalse();
            expectUntouched($database);
        });
    });

    test("{$engine}: ledger tables are said to stay under another name, and do not stop a later run", function () {
        SetupApp::run('sqlsrv', function (SetupApp $app): void {
            $database = $app->database();
            $connection = DB::connection($database->connection);
            // Servers before 2022 have no ledger tables, and no columns to ask about them.
            $ledger = (int) $database->serverVersion() >= 16;

            if ($ledger) {
                SqlServer::run($connection, 'create table accounts (id int primary key) with (system_versioning = on, ledger = on)');
                SqlServer::run($connection, 'create table entries (id int primary key, account_id int references accounts (id)) with (ledger = on (append_only = on))');
            }

            [$exit, $output] = freshRun($database, ['--drop-views' => true]);

            expect($exit)->toBe(0)
                ->and(str_contains($output, 'MSSQL_DroppedLedgerTable_'))->toBe($ledger)
                ->and(str_contains($output, 'dbo.accounts, dbo.entries'))->toBe($ledger)
                ->and(tablesAfterFresh($database))->toContain('load_parents');

            // The test trait takes what is kept for nothing that it would drop.
            $connection->getSchemaBuilder()->drop('migrations');
            $connection->getSchemaBuilder()->drop('later');
            $connection->getSchemaBuilder()->drop('load_children');
            $connection->getSchemaBuilder()->drop('load_parents');
            app(PrepareTestDatabase::class)->from(['--database' => $database->connection, '--drop-views' => true]);

            [$exit, $output] = freshRun($database, ['--drop-views' => true]);

            expect($exit)->toBe(0)
                ->and(str_contains($output, 'SQL Server keeps ledger tables'))->toBeFalse();
        });
    });

    test("{$engine}: one session serves the wipe and the load, whatever the connection is split into", function (string $suffix) {
        SetupApp::run('sqlsrv', function (SetupApp $app) use ($suffix): void {
            $database = $app->database();
            oldTables($database);
            $here = ['database' => $database->name];
            config(["database.connections.{$database->connection}.read" => $here, "database.connections.{$database->connection}.write" => $here]);
            DB::purge($database->connection);

            expect(freshRun($database->connection.$suffix)[0])->toBe(0);
        });
    })->with(['plain' => '', '::write' => '::write', '::read' => '::read']);

    test("{$engine}: a migration that fails after the commit is said to have cost the old tables, which are named", function () {
        SetupApp::run('sqlsrv', function (SetupApp $app): void {
            $database = $app->database();
            oldTables($database);
            // Its own name: Laravel keeps what it has required from a path.
            file_put_contents(database_path('migrations/2024_03_01_000000_fails_after_the_commit.php'), <<<'PHP'
                <?php

                return new class extends Illuminate\Database\Migrations\Migration
                {
                    public function up(): void
                    {
                        // As an application may, which blanks the names that are read afterwards.
                        Illuminate\Support\Facades\DB::getPdo()->setAttribute(PDO::ATTR_CASE, PDO::CASE_UPPER);

                        throw new LogicException('not today');
                    }
                };
                PHP);

            [$exit, $output] = freshRun($database);

            expect($exit)->toBe(1)
                ->and($output)->toContain('the old tables were dropped')->toContain('dbo.load_parents')
                ->and(str_contains($output, 'Nothing was dropped'))->toBeFalse();
        });
    });
}

foreach ($plan->skip as $engine => $reason) {
    test("{$engine}: phema:setup:fresh wipes and loads in one transaction")->skip($reason);
}
