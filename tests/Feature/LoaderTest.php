<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\FakeSchema;
use Phema\Tests\Support\TestDatabase;

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');

foreach ($plan->run as $engine) {
    test("{$engine}: circular and self-referencing foreign keys load", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $schema = new FakeSchema(function (): void {
                Schema::create('alpha', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('beta_id')->nullable();
                    $table->foreign(['beta_id'], 'alpha_beta_id_foreign')->references(['id'])->on('beta');
                });
                Schema::create('beta', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('alpha_id')->nullable();
                    $table->unsignedBigInteger('parent_id')->nullable();
                    $table->foreign(['alpha_id'], 'beta_alpha_id_foreign')->references(['id'])->on('alpha');
                    $table->foreign(['parent_id'], 'beta_parent_id_foreign')->references(['id'])->on('beta');
                });
            }, ['2024_01_01_000000_create_alpha_table', '2024_01_01_000001_create_beta_table']);

            app(Loader::class)->load(DB::connection($database->connection), $schema);
            $builder = Schema::connection($database->connection);

            expect($builder->getForeignKeys('alpha'))->toHaveCount(1)
                ->and($builder->getForeignKeys('beta'))->toHaveCount(2)
                ->and(array_column($builder->getForeignKeys('beta'), 'foreign_table'))->toContain('alpha', 'beta')
                ->and(data_get($builder->getForeignKeys('alpha')[0] ?? null, 'foreign_table'))->toBe('beta');

            DB::connection($database->connection)->table('alpha')->insert(['beta_id' => null]);
            DB::connection($database->connection)->table('beta')->insert(['alpha_id' => 1, 'parent_id' => 1]);
            DB::connection($database->connection)->table('alpha')->where('id', 1)->update(['beta_id' => 1]);

            expect(DB::connection($database->connection)->table('alpha')->value('beta_id'))->toEqual(1);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });

    test("{$engine}: the connection prefix applies to tables and foreign keys", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            config(["database.connections.{$database->connection}.prefix" => 'tenant_']);
            DB::purge($database->connection);

            $schema = new FakeSchema(function (): void {
                Schema::create('users', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
                Schema::create('posts', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('user_id');
                    $table->foreign(['user_id'], 'posts_user_id_foreign')->references(['id'])->on('users');
                });
            });

            app(Loader::class)->load(DB::connection($database->connection), $schema);
            $builder = Schema::connection($database->connection);

            expect($builder->hasTable('users'))->toBeTrue()
                ->and($builder->hasTable('posts'))->toBeTrue()
                ->and(data_get($builder->getForeignKeys('posts')[0] ?? null, 'foreign_table'))->toBe('tenant_users');
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('a custom migrations table records one batch per name', function () use ($engine) {
        $database = TestDatabase::fresh($engine);
        $files = new Filesystem;
        $directory = sys_get_temp_dir().'/phema_rollback_'.bin2hex(random_bytes(6));
        $files->makeDirectory($directory);

        foreach (['2024_01_01_000000_first', '2024_01_01_000001_second', '2024_01_01_000002_third'] as $migration) {
            $files->put("{$directory}/{$migration}.php", <<<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void {}

    public function down(): void {}
};
PHP);
        }

        try {
            config(['database.migrations' => ['table' => 'schema_migrations']]);
            app()->forgetInstance('migration.repository');
            app()->forgetInstance('migrator');

            $schema = new FakeSchema(function (): void {
                Schema::create('examples', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
            }, ['2024_01_01_000000_first', '2024_01_01_000001_second', '2024_01_01_000002_third']);

            app(Loader::class)->load(DB::connection($database->connection), $schema);

            app(Migrator::class)->usingConnection($database->connection, function (): void {
                $repository = app(Migrator::class)->getRepository();

                expect($repository->getMigrationBatches())->toBe([
                    '2024_01_01_000000_first' => 1,
                    '2024_01_01_000001_second' => 2,
                    '2024_01_01_000002_third' => 3,
                ])->and($repository->getMigrations(1))->toHaveCount(1)
                    ->and(data_get($repository->getMigrations(1)[0] ?? null, 'migration'))->toBe('2024_01_01_000002_third');
            });

            expect(Schema::connection($database->connection)->hasTable('schema_migrations'))->toBeTrue()
                ->and(Schema::connection($database->connection)->hasTable('migrations'))->toBeFalse();

            $migrator = app(Migrator::class);
            $migrator->usingConnection($database->connection, fn () => $migrator->rollback([$directory], ['step' => 1]));
            $migrator->usingConnection($database->connection, function () use ($migrator): void {
                expect($migrator->getRepository()->getRan())->toBe([
                    '2024_01_01_000000_first',
                    '2024_01_01_000001_second',
                ]);
            });
        } finally {
            $files->deleteDirectory($directory);
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('mysql', 'mariadb')->run as $engine) {
    test("{$engine}: backslashes survive defaults and table comments", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $schema = new FakeSchema(function (): void {
                Schema::create('settings', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->string('class_name')->default('App\Models\User');
                    $table->comment('Backslashes in App\Models\User');
                });
            });

            app(Loader::class)->load(DB::connection($database->connection), $schema);
            $builder = Schema::connection($database->connection);

            $table = collect($builder->getTables())->firstWhere('name', 'settings');

            if ($table === null) {
                throw new RuntimeException('The settings table is missing.');
            }

            DB::connection($database->connection)->table('settings')->insert(['id' => 1]);

            expect(DB::connection($database->connection)->table('settings')->value('class_name'))->toBe('App\Models\User')
                ->and($table['comment'])->toBe('Backslashes in App\Models\User');
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });

    test("{$engine}: NO_BACKSLASH_ESCAPES refuses before changing anything", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $connection = DB::connection($database->connection);
            $connection->statement("set session sql_mode = concat(@@session.sql_mode, ',NO_BACKSLASH_ESCAPES')");

            $schema = new FakeSchema(function (): void {
                Schema::create('refused', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
            });

            expect(fn () => app(Loader::class)->load($connection, $schema))
                ->toThrow(LoadFailed::class, 'NO_BACKSLASH_ESCAPES');
            expect(Schema::connection($database->connection)->hasTable('refused'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    foreach (['geometry' => 'postgis', 'geography' => 'postgis', 'vector' => 'vector'] as $type => $extension) {
        test("PostgreSQL creates {$extension} for {$type} columns", function () use ($engine, $type, $extension) {
            $database = TestDatabase::fresh($engine);

            try {
                $connection = DB::connection($database->connection);
                $statements = [];
                $connection->listen(function (QueryExecuted $query) use (&$statements): void {
                    $statements[] = $query->sql;
                });

                $schema = new FakeSchema(function () use ($type): void {
                    Schema::create('examples', function (Blueprint $table) use ($type): void {
                        $table->bigIncrements('id');
                        match ($type) {
                            'geometry' => $table->geometry('value'),
                            'geography' => $table->geography('value'),
                            'vector' => $table->vector('value', 3),
                        };
                    });
                });

                app(Loader::class)->load($connection, $schema);

                expect($statements)->toContain("create extension if not exists \"{$extension}\"")
                    ->and($connection->scalar('select count(*) from pg_extension where extname = ?', [$extension]))
                    ->toBe(1)
                    ->and(data_get(collect(Schema::connection($database->connection)->getColumns('examples'))->firstWhere('name', 'value'), 'type_name'))
                    ->toBe($type);
            } finally {
                TestDatabase::dropAll([$database]);
            }
        });
    }
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('PostgreSQL deferred keys keep actions and constraint attributes', function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $schema = new FakeSchema(function (): void {
                Schema::create('parents', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
                Schema::create('children', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('parent_id')->nullable();
                    $table->foreign(['parent_id'], 'children_parent_id_foreign')->references(['id'])->on('parents')
                        ->onUpdate('cascade')->deferrable()->initiallyImmediate(false)->notValid();
                });
            });

            app(Loader::class)->load(DB::connection($database->connection), $schema);
            $constraint = DB::connection($database->connection)->selectOne(
                "select condeferrable, condeferred, convalidated from pg_constraint where conname = 'children_parent_id_foreign'"
            );
            $foreign = Schema::connection($database->connection)->getForeignKeys('children');

            expect(data_get($constraint, 'condeferrable'))->toBeTrue()
                ->and(data_get($constraint, 'condeferred'))->toBeTrue()
                ->and(data_get($constraint, 'convalidated'))->toBeFalse()
                ->and(data_get($foreign[0] ?? null, 'on_update'))->toBe('cascade');
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('mysql', 'pgsql', 'sqlsrv')->run as $engine) {
    test("{$engine}: a purged connection object still builds every foreign key", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $stale = DB::connection($database->connection);
            DB::purge($database->connection);

            $schema = new FakeSchema(function (): void {
                Schema::create('parents', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
                Schema::create('children', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('parent_id');
                    $table->foreign(['parent_id'], 'children_parent_id_foreign')->references(['id'])->on('parents');
                });
            });

            app(Loader::class)->load($stale, $schema);

            expect(Schema::connection($database->connection)->getForeignKeys('children'))->toHaveCount(1);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('PostgreSQL read-write suffixes use the same connection for definitions and keys', function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $schema = new FakeSchema(function (): void {
                Schema::create('parents', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
                Schema::create('children', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('parent_id');
                    $table->foreign(['parent_id'], 'children_parent_id_foreign')->references(['id'])->on('parents');
                });
            });

            app(Loader::class)->load(DB::connection($database->connection.'::write'), $schema);

            expect(Schema::connection($database->connection)->getForeignKeys('children'))->toHaveCount(1);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('mysql')->run as $engine) {
    test('deferred keys retain an explicitly named secondary connection', function () use ($engine) {
        $databases = [];

        try {
            $a = $databases[] = TestDatabase::fresh($engine, 'a');
            $b = $databases[] = TestDatabase::fresh($engine, 'b');
            $secondary = $b->connection;
            $schema = new FakeSchema(function () use ($secondary): void {
                Schema::connection($secondary)->create('parents', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
                Schema::connection($secondary)->create('children', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('parent_id');
                    $table->foreign(['parent_id'], 'children_parent_id_foreign')->references(['id'])->on('parents');
                });
            }, ['2024_01_01_000000_secondary']);

            app(Loader::class)->load(DB::connection($a->connection), $schema);

            expect(Schema::connection($b->connection)->getForeignKeys('children'))->toHaveCount(1)
                ->and(DB::connection($a->connection)->table('migrations')->count())->toBe(1)
                ->and(Schema::connection($a->connection)->hasTable('children'))->toBeFalse();
        } finally {
            TestDatabase::dropAll($databases);
        }
    });
}

foreach (Engines::only('mysql')->run as $engine) {
    test('nested loads preserve the outer deferred keys', function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $inner = new FakeSchema(function (): void {
                Schema::create('inner_parents', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
                Schema::create('inner_children', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('parent_id');
                    $table->foreign(['parent_id'], 'inner_children_parent_id_foreign')->references(['id'])->on('inner_parents');
                });
            });
            $outer = new FakeSchema(function () use ($database, $inner): void {
                Schema::create('outer_parents', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
                Schema::create('outer_children', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('parent_id');
                    $table->foreign(['parent_id'], 'outer_children_parent_id_foreign')->references(['id'])->on('outer_parents');
                });

                app(Loader::class)->load(DB::connection($database->connection), $inner);
            });

            app(Loader::class)->load(DB::connection($database->connection), $outer);

            expect(Schema::connection($database->connection)->getForeignKeys('inner_children'))->toHaveCount(1)
                ->and(Schema::connection($database->connection)->getForeignKeys('outer_children'))->toHaveCount(1);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('existing migration rows are kept and new duplicates log once after the highest batch', function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $migrator = app(Migrator::class);
            $migrator->usingConnection($database->connection, function () use ($migrator): void {
                $repository = $migrator->getRepository();
                $repository->createRepository();
                $repository->log('2024_01_01_000000_old', 7);
                $repository->log('2024_01_01_000001_m1', 3);
            });
            $schema = new FakeSchema(function (): void {
                Schema::create('examples', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
            }, ['2024_01_01_000001_m1', '2024_01_01_000002_m2', '2024_01_01_000002_m2']);

            app(Loader::class)->load(DB::connection($database->connection), $schema);

            $migrator->usingConnection($database->connection, function () use ($migrator): void {
                expect($migrator->getRepository()->getMigrationBatches())->toBe([
                    '2024_01_01_000001_m1' => 3,
                    '2024_01_01_000000_old' => 7,
                    '2024_01_01_000002_m2' => 8,
                ])->and($migrator->getRepository()->getRan())->toHaveCount(3);
            });
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('PostgreSQL refuses a search path with no current schema', function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $connection = DB::connection($database->connection);
            $connection->statement('set session search_path to phema_missing_schema');
            $schema = new FakeSchema(function (): void {
                Schema::create('refused', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
            });

            expect(fn () => app(Loader::class)->load($connection, $schema))
                ->toThrow(LoadFailed::class, 'current_schema() is null');
            expect(Schema::connection($database->connection)->hasTable('refused'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach ($plan->skip as $engine => $reason) {
    test("{$engine}: loader integration")->skip($reason);
}
