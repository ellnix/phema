<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Dump\SchemaFile;
use Phema\Load\Loader;
use Phema\Tests\Support\Ddl;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SqlServerEngine;
use Phema\Tests\Support\TestDatabase;

/*
 * A schema file written on SQL Server, loaded on every other engine.
 */
$source = Engines::only('sqlsrv');
$targets = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql');

// An engine CI did not ask for registers nothing, since CI fails on a skip.
foreach ($source->skip + $targets->skip as $engine => $reason) {
    it("loads a SQL Server dump on {$engine}")->skip($reason);
}

beforeEach(fn () => SqlServerEngine::register());

/**
 * Dumps what $make puts into a SQL Server database, then runs $test with an
 * empty database of the target and what loads the file into it.
 *
 * @param  Closure(string): void  $make  Given the connection of the source.
 * @param  Closure(TestDatabase, Closure(): void, string): void  $test
 */
function fromSqlServer(string $engine, Closure $make, Closure $test): void
{
    $databases = [];
    $path = sys_get_temp_dir().'/'.Engines::databaseName('a').'.portable.php';

    try {
        $from = $databases[] = TestDatabase::fresh('sqlsrv', 'a');
        $to = $databases[] = TestDatabase::fresh($engine, 'b');
        config(['phema.schema_file' => $path, 'phema.dumps_enabled' => true]);
        $make($from->connection);

        expect(Artisan::call('phema:dump', ['--database' => $from->connection]))->toBe(0, Artisan::output());

        $test($to, fn () => app(Loader::class)->load(DB::connection($to->connection), app(SchemaFile::class)->load()), (string) file_get_contents($path));
    } finally {
        if (is_file($path)) {
            unlink($path);
        }

        TestDatabase::dropAll($databases);
    }
}

foreach ($source->run === [] ? [] : $targets->run as $engine) {
    // MySQL and MariaDB would take the backslashes for escapes.
    it("keeps the backslashes of enum values from a SQL Server dump on {$engine}", function () use ($engine) {
        $values = ['a\\b', 'n\\n', 'c\\\\d', 'end\\', "q\\'r"];

        fromSqlServer($engine, function (string $connection) use ($values): void {
            Schema::connection($connection)->create('t', function (Blueprint $table) use ($values): void {
                $table->increments('id');
                $table->integer('k')->nullable();
                // SQL Server's grammar writes the values as they are, so the quote is doubled here.
                $table->enum('e', array_map(fn (string $value): string => str_replace("'", "''", $value), $values))->default('a\\b');
            });
        }, function (TestDatabase $to, Closure $load) use ($values): void {
            $load();
            $connection = DB::connection($to->connection);

            foreach ($values as $value) {
                $connection->table('t')->insert(['e' => $value]);
            }

            $connection->table('t')->insert(['k' => 1]);

            expect($connection->table('t')->orderBy('id')->pluck('e')->all())->toBe([...$values, 'a\\b']);
        });
    });

    it("loads a SQL Server dump of ordinary migrations on {$engine}", function () use ($engine) {
        fromSqlServer($engine, function (string $connection): void {
            $schema = Schema::connection($connection);
            $schema->create('users', function (Blueprint $table): void {
                $table->id();
                $table->uuid('public_id')->unique();
                $table->string('email')->unique();
                $table->string('name', 100)->default("O'Brien");
                $table->boolean('active')->default(true);
                $table->enum('role', ['admin', 'member'])->default('member');
                $table->tinyInteger('level')->default(200);
                $table->timestamps();
            });
            $schema->create('posts', function (Blueprint $table): void {
                $table->increments('id');
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->unsignedInteger('parent_id')->nullable();
                $table->string('title');
                $table->text('body')->nullable();
                $table->json('meta')->nullable();
                $table->decimal('price', 12, 4)->default(0);
                $table->integer('views')->default(-1);
                $table->date('day')->useCurrent();
                $table->time('at')->nullable();
                $table->dateTime('published_at')->useCurrent();
                $table->dateTimeTz('zoned_at', 3)->nullable();
                $table->double('score')->nullable();
                $table->binary('raw')->nullable();
                $table->geometry('shape')->nullable();
                $table->index(['title', 'day']);
                // Without an action: SQL Server itself takes no other from a table to itself.
                $table->foreign('parent_id')->references('id')->on('posts');
            });
        }, function (TestDatabase $to, Closure $load): void {
            $load();
            $connection = DB::connection($to->connection);
            $loaded = Schema::connection($to->connection);

            expect($loaded->getColumnListing('users'))->toBe(['id', 'public_id', 'email', 'name', 'active', 'role', 'level', 'created_at', 'updated_at'])
                ->and($loaded->getColumnListing('posts'))->toHaveCount(15)
                ->and($loaded->getForeignKeys('posts'))->toHaveCount(2);

            $user = $connection->table('users')->insertGetId(['public_id' => '0b0f7a1e-2c8a-4f7e-9d55-0a6f3f0f2b11', 'email' => 'a@b.c']);
            // More than 64 KB, which MySQL's "text" would not hold.
            $connection->table('posts')->insert(['user_id' => $user, 'title' => 't', 'body' => str_repeat('x', 70000)]);
            $row = (array) $connection->table('users')->join('posts', 'posts.user_id', '=', 'users.id')
                ->first(['users.name', 'users.role', 'users.level', 'posts.views', 'posts.body']);

            expect([$row['name'], $row['role'], is_numeric($row['level']) ? (int) $row['level'] : null,
                is_numeric($row['views']) ? (int) $row['views'] : null, is_string($row['body']) ? strlen($row['body']) : null])
                ->toBe(["O'Brien", 'member', 200, -1, 70000])
                ->and(fn () => $connection->table('users')->insert(['public_id' => '1b0f7a1e-2c8a-4f7e-9d55-0a6f3f0f2b11', 'email' => 'x@y.z', 'role' => 'owner']))
                ->toThrow(QueryException::class);
        });
    });

    // The claims of the design about types that do not travel as they are.
    it("writes a column so that {$engine} takes it, or refuses the load", function (string $column, array $refusedBy, ?int $binaryBytes = null) use ($engine) {
        fromSqlServer($engine, function (string $connection) use ($column): void {
            Ddl::run(DB::connection($connection), "create table t (id int not null, c {$column})");
        }, function (TestDatabase $to, Closure $load) use ($engine, $refusedBy, $binaryBytes): void {
            if (in_array($engine, $refusedBy, true)) {
                expect($load)->toThrow(Exception::class);

                return;
            }

            $load();
            expect(Schema::connection($to->connection)->getColumnListing('t'))->toBe(['id', 'c']);

            if ($binaryBytes !== null) {
                // Laravel's binary() is a blob on MySQL and MariaDB, which holds 64 KB.
                $insert = fn () => DB::connection($to->connection)->insert(
                    'insert into t (id, c) values (1, ?)', [str_repeat('x', $binaryBytes)],
                );

                in_array($engine, ['mysql', 'mariadb'], true) ? expect($insert)->toThrow(QueryException::class) : expect($insert())->toBeTrue();
            }
        });
    })->with([
        'seven digits of a second' => ['datetime2(7) not null', ['mysql', 'mariadb']],
        'six digits of a second' => ['datetime2(6) not null', []],
        'an offset with seven digits' => ['datetimeoffset(7) not null', []],
        'a time with seven digits' => ['time(7) not null', []],
        'a computed column' => ['as (id + 1)', ['sqlite', 'mysql', 'mariadb', 'pgsql']],
        'a collation' => ['nvarchar(9) collate Latin1_General_BIN2 not null', ['sqlite', 'mysql', 'mariadb', 'pgsql']],
        'the largest binary' => ['varbinary(max) null', [], 70000],
    ]);
}
