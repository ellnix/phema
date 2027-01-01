<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\MariaDbGrammar;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Fluent;
use Phema\Dump\SchemaFile;
use Phema\Load\LoadBlueprint;
use Phema\Load\Loader;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SetupApp;
use Phema\Tests\Support\TestDatabase;

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');
const NOT_CHECKED = 'changed by hand beyond what Phema can check';

/** A schema file as phema:dump writes it, with the given code as its definition(). */
function definitionFile(SetupApp $app, string $body): void
{
    config(['phema.schema_file' => $app->file('custom.php', <<<PHP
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
                return [];
            }
        };
        PHP)]);
}

/** A Schema::create() as a dump has it. */
function created(string $table, string $lines = '$table->bigIncrements(\'id\');'): string
{
    return "Schema::create('{$table}', function (Blueprint \$table) { {$lines} });\n";
}

/** @return array{int, string} */
function fresh(TestDatabase $database): array
{
    $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection]);

    return [$exit, Artisan::output()];
}

foreach ($plan->run as $engine) {
    test("{$engine}: phema:setup:fresh drops nothing for what the load would refuse in a dump", function (string $body, string $message) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($body, $message): void {
            $database = $app->database();
            SetupApp::precious($database);
            definitionFile($app, $body);

            [$exit, $output] = fresh($database);

            expect($exit)->toBe(1)
                ->and($output)->toContain($message)->toContain('Nothing was dropped.')
                ->and(str_contains($output, 'cannot roll back'))->toBeFalse()
                ->and(str_contains($output, NOT_CHECKED))->toBeFalse()
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep')
                ->and(SetupApp::schema($database)->hasTable('first'))->toBeFalse();
        });
    })->with([
        'an expression, in a later table' => [
            created('first').created('second', '$table->string(\'value\')->default(DB::raw(\'\\\'a\\\') --\'));'),
            'table [second]',
        ],
        'a foreign key, added after the tables' => [
            created('first').created('second', '$table->unsignedBigInteger(\'first_id\'); $table->foreign(\'first_id\')->references(\'id\')->on(\'first\')->onDelete(\'cascade) --\');'),
            'table [second]',
        ],
        'an argument of the wrong type' => [
            created('first', '$table->string([1], [2]);'),
            'first',
        ],
    ]);

    test("{$engine}: a file that may not run twice is loaded as it is, with a warning", function (string $body) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($body, $engine): void {
            $database = $app->database('a');
            $other = $app->database('b');
            SetupApp::precious($database);
            SetupApp::precious($other);
            // Its own names: PHP keeps what it has declared and required for the whole run.
            $unique = bin2hex(random_bytes(6));
            $wanted = created('wanted');
            $uses = '<?php use Illuminate\\Database\\Schema\\Blueprint; use Illuminate\\Support\\Facades\\Schema; ';
            $app->file("tables_{$unique}.php", $uses.$wanted);
            $app->file("helper_{$unique}.php", "<?php function helper_{$unique}(): void {}");
            definitionFile($app, str_replace(
                ['UNIQUE', 'OTHER', 'WANTED'],
                [$unique, $other->connection, $wanted],
                $body,
            ));

            [$exit, $output] = fresh($database);

            // SQL Server can undo the wipe, and has nothing to warn of.
            expect(str_contains($output, NOT_CHECKED))->toBe($engine !== 'sqlsrv')
                ->and($exit)->toBe(0)
                ->and(SetupApp::schema($database)->hasTable('wanted'))->toBeTrue();
        });
    })->with([
        'require_once' => ["require_once __DIR__.'/tables_UNIQUE.php';"],
        'a static guard' => ['static $done = false; if ($done) { return; } $done = true; WANTED'],
        'a function inside' => ['function inner_UNIQUE(): void {} WANTED'],
        'a required function' => ["require __DIR__.'/helper_UNIQUE.php'; WANTED"],
        'raw PDO' => ["DB::getPdo()->exec('create table once_only (id integer)'); WANTED"],
        'a built connection' => ["DB::build(config('database.connections.OTHER'))->statement('create table once_only (id integer)'); WANTED"],
        'a connection of its own' => ["config(['database.connections.extra' => config('database.connections.OTHER')]); DB::connection('extra')->statement('create table once_only (id integer)'); WANTED"],
        'a purge' => ["DB::connection('OTHER')->statement('create table once_only (id integer)'); DB::purge('OTHER'); WANTED"],
        // Not a table: MySQL and MariaDB would commit the transaction around it.
        'a transaction elsewhere' => ["DB::connection('OTHER')->transaction(fn () => DB::connection('OTHER')->table('precious')->insert(['value' => 'once'])); WANTED"],
        'a transaction of its own' => ["DB::beginTransaction(); if (Schema::hasTable('wanted')) { throw new LogicException('there'); } DB::commit(); WANTED"],
    ]);

    test("{$engine}: an edited file that the load refuses fails after the wipe, and says what that cost", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($engine): void {
            $database = $app->database();
            SetupApp::precious($database);
            definitionFile($app, 'Schema::disableForeignKeyConstraints(); '.created('first', '$table->string(\'value\')->default(DB::raw(\'\\\'a\\\') --\'));'));

            [$exit, $output] = fresh($database);

            $undone = $engine === 'sqlsrv';

            expect($exit)->toBe(1)
                ->and($output)->toContain($undone ? 'Nothing was dropped.' : 'the old tables were dropped')
                ->and(str_contains($output, NOT_CHECKED))->toBe(! $undone)
                ->and(SetupApp::schema($database)->hasTable('precious'))->toBe($undone);
        });
    });

    test("{$engine}: a dump with foreign keys that have their index passes the check", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            definitionFile($app, created('first').created('second', '$table->unsignedBigInteger(\'first_id\'); $table->index(\'first_id\'); $table->foreign(\'first_id\')->references(\'id\')->on(\'first\');'));

            [$exit, $output] = fresh($database);

            expect($exit)->toBe(0)
                ->and(str_contains($output, NOT_CHECKED))->toBeFalse()
                ->and(SetupApp::schema($database)->getForeignKeys('second'))->toHaveCount(1);
        });
    });

    test("{$engine}: names beyond ASCII pass the check", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            definitionFile($app, created('Défauts'));

            [$exit, $output] = fresh($database);

            expect($exit)->toBe(0)
                ->and(str_contains($output, NOT_CHECKED))->toBeFalse()
                ->and(SetupApp::schema($database)->hasTable('Défauts'))->toBeTrue();
        });
    });

    test("{$engine}: the check makes no connection but the one that is set up", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database('a');
            $other = $app->database('b');
            $made = [];
            Event::listen(function (ConnectionEstablished $event) use (&$made): void {
                $made[] = $event->connectionName;
            });

            expect(fresh($database)[0])->toBe(0)
                ->and(array_values(array_diff(array_unique($made), [$database->connection])))->toBe([]);
        });
    });

    test("{$engine}: the check sends nothing, also where the schema builder has a blueprint of its own", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            // A table of the file is there already, so a statement of the check would fail.
            SetupApp::precious($database, 'load_parents');
            app()->bind('db.schema', function () {
                $builder = DB::connection()->getSchemaBuilder();
                // Laravel 12 does not pass the connection to a resolver.
                $builder->blueprintResolver(function (mixed ...$arguments): Blueprint {
                    $connection = DB::connection();

                    if ($arguments[0] instanceof Connection) {
                        $connection = array_shift($arguments);
                    }

                    assert($connection instanceof Connection);
                    [$table, $callback] = $arguments;
                    assert(is_string($table) && ($callback === null || $callback instanceof Closure));

                    return new Blueprint($connection, $table, $callback);
                });

                return $builder;
            });

            [$exit, $output] = fresh($database);

            expect($output)->not->toContain('Nothing was dropped.')
                ->and($exit)->toBe(0);
        });
    });

    test("{$engine}: nothing of a refused check is left for the next load", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            definitionFile($app, created('second', '$table->unsignedBigInteger(\'first_id\'); $table->foreign(\'first_id\')->references(\'id\')->on(\'never_made\');')
                .created('third', '$table->string(\'value\')->default(DB::raw(\'\\\'a\\\') --\'));'));
            expect(fresh($database)[0])->toBe(1);

            $pending = LoadBlueprint::suspendPending();
            LoadBlueprint::restorePending($pending);
            expect($pending->keys)->toBe([])->and($pending->dryRun)->toBeFalse();

            config(['phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php']);

            expect(fresh($database)[0])->toBe(0);
        });
    });
}

foreach (Engines::only('mysql', 'mariadb')->run as $engine) {
    test("{$engine}: the check compiles the statement a table is created with", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($engine): void {
            $database = $app->database();
            SetupApp::precious($database);
            definitionFile($app, created('first', '$table->bigIncrements(\'id\'); $table->unique(\'id\');'));
            $connection = DB::connection($database->connection);
            // As a Laravel release would that writes an index another way. The wipe
            // makes a new connection, so only the check before it sees this.
            $connection->setSchemaGrammar($engine === 'mariadb'
                ? new class($connection) extends MariaDbGrammar
                {
                    /** @param  Fluent<string, mixed>  $command */
                    public function compileUnique(Blueprint $blueprint, Fluent $command): string
                    {
                        return 'create unique index other on first (id)';
                    }
                }
                : new class($connection) extends MySqlGrammar
                {
                    /** @param  Fluent<string, mixed>  $command */
                    public function compileUnique(Blueprint $blueprint, Fluent $command): string
                    {
                        return 'create unique index other on first (id)';
                    }
                });

            [$exit, $output] = fresh($database);

            expect($exit)->toBe(1)
                ->and($output)->toContain('does not know how this Laravel version writes an index')
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');
        });
    });
}

foreach (Engines::only('mariadb')->run as $engine) {
    test('a hash index is not made again during the check', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            definitionFile($app, created('first', '$table->string(\'value\', 100); $table->unique(\'value\', \'value_hash\', \'hash\'); $table->comment(\'c\');'));
            // The same table, with rows that an ALTER TABLE of the check would have to pass.
            expect(fresh($database)[0])->toBe(0);
            SetupApp::table($database, 'first')->insert(['value' => 'keep']);
            $before = DB::connection($database->connection)->select('show create table `first`');
            $sent = [];
            DB::connection($database->connection)->beforeExecuting(function (string $sql, array $bindings, Connection $connection) use (&$sent): void {
                if (! $connection->pretending() && str_starts_with($sql, 'alter table `first`')) {
                    $sent[] = $sql;
                }
            });

            app(Loader::class)->dryRun(DB::connection($database->connection), app(SchemaFile::class)->load());

            expect($sent)->toBe([])
                ->and(DB::connection($database->connection)->select('show create table `first`'))->toEqual($before);
        });
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('an extension that the load would create does not hide a later refusal', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            SetupApp::precious($database);
            definitionFile($app, created('first', '$table->geometry(\'place\');')
                .created('second', '$table->string(\'value\')->default(DB::raw(\'\\\'a\\\') --\'));'));

            [$exit, $output] = fresh($database);

            expect($exit)->toBe(1)
                ->and($output)->toContain('table [second]')->toContain('Nothing was dropped.')
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep')
                ->and(SetupApp::table($database, 'pg_extension')->pluck('extname'))->not->toContain('postgis');
        });
    });
}
