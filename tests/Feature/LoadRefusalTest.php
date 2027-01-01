<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Dump\Dumper;
use Phema\Dump\DumpFailed;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\PhemaSchema;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

/*
 * Each rule for what is copied into a statement, told apart from the error a
 * server would give without it: the refusal itself, and nothing left behind.
 */
$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');

/**
 * Loads table "t" and returns why that was refused, or null.
 */
function refusedLoad(Connection $connection, Closure $columns): ?string
{
    $schema = new class($columns) extends PhemaSchema
    {
        public function __construct(private readonly Closure $columns) {}

        public function definition(): void
        {
            Schema::create('t', $this->columns);
        }

        public function migrations(): array
        {
            return [];
        }
    };

    try {
        app(Loader::class)->load($connection, $schema);
    } catch (LoadFailed $exception) {
        return $exception->getMessage();
    }

    return null;
}

foreach ($plan->run as $engine) {
    it("refuses a name that is not a plain one on {$engine}", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $connection = DB::connection($database->connection);
            $failure = refusedLoad($connection, function (Blueprint $table) {
                $table->string('c', 20)->collation('not a name');
            });

            expect($failure)->toContain('[c] (collation) is not a plain name')
                ->and($connection->getSchemaBuilder()->hasTable('t'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });

    it("refuses a foreign key action that is none on {$engine}", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $connection = DB::connection($database->connection);
            $failure = refusedLoad($connection, function (Blueprint $table) {
                $table->integer('k')->primary();
                $table->foreign('k')->references('k')->on('t')->onDelete('cascade, extra int');
            });

            expect($failure)->toContain('(onDelete) is not a foreign key action')
                ->and($connection->getSchemaBuilder()->hasTable('t'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });

    it("refuses an enum value that leaves its quotes on {$engine}", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $connection = DB::connection($database->connection);
            $failure = refusedLoad($connection, function (Blueprint $table) {
                // A schema file doubles the quotes; this one does not.
                $table->enum('c', ["a', 'b"]);
            });

            expect($failure)->toContain('[c] (allowed) does not stay between the quotes')
                ->and($connection->getSchemaBuilder()->hasTable('t'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

// Their foreign keys are added when every table exists, and their DDL cannot be rolled back.
foreach (array_intersect(['mysql', 'mariadb'], $plan->run) as $engine) {
    it("checks the foreign keys of a table before the table is made on {$engine}", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $connection = DB::connection($database->connection);
            $connection->getSchemaBuilder()->create('p', fn (Blueprint $table) => $table->integer('k')->primary());
            $failure = refusedLoad($connection, function (Blueprint $table) {
                $table->integer('k');
                $table->foreign('k')->references('k')->on('p')->onUpdate('restrict; drop table p');
            });

            expect($failure)->toContain('table [t]', '(onUpdate) is not a foreign key action')
                ->and($connection->getSchemaBuilder()->hasTable('t'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

if (in_array('sqlite', $plan->run, true)) {
    it('does not dump from SQLite an expression that loading into SQLite would refuse', function () {
        $database = TestDatabase::fresh('sqlite');
        $path = sys_get_temp_dir().'/'.Engines::databaseName('a').'.refusal.php';

        try {
            config(['phema.schema_file' => $path, 'phema.dumps_enabled' => true]);
            // SQLite takes a byte order mark for a space.
            DB::connection($database->connection)->statement("create table t (c text default ('x' \u{FEFF}))");

            try {
                app(Dumper::class)->dump(DB::connection($database->connection));
                $problems = [];
            } catch (DumpFailed $exception) {
                $problems = array_map(fn ($problem): string => "{$problem->key()} {$problem->reason}", $exception->translation->problems);
            }

            expect($problems)->toBe(['column:t.c has an expression that has a byte order mark outside a string'])
                ->and(is_file($path))->toBeFalse();
        } finally {
            if (is_file($path)) {
                unlink($path);
            }

            TestDatabase::dropAll([$database]);
        }
    });
}

if (in_array('pgsql', $plan->run, true)) {
    // The file is UTF-8, whatever the connection was set up to send.
    it('loads into PostgreSQL over a connection with another client_encoding', function () {
        $database = TestDatabase::fresh('pgsql', 'a', ['charset' => 'latin1']);

        try {
            $connection = DB::connection($database->connection);
            expect($connection->scalar('show client_encoding'))->toBe('LATIN1');

            $failure = refusedLoad($connection, function (Blueprint $table) {
                $table->integer('k');
                $table->string('c', 20)->default('é');
            });
            $connection->table('t')->insert(['k' => 1]);

            expect($failure)->toBeNull()
                ->and($connection->scalar("select encode(convert_to(c, 'UTF8'), 'hex') from t"))->toBe(bin2hex('é'))
                ->and($connection->scalar('show client_encoding'))->toBe('LATIN1');
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach ($plan->skip as $engine => $reason) {
    it("refuses what would leave its place on {$engine}")->skip($reason);
}
