<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\FakeSchema;
use Phema\Tests\Support\TestDatabase;

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql');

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

            DB::connection($database->connection)->table('alpha')->insert(['id' => 1]);
            DB::connection($database->connection)->table('beta')->insert(['id' => 1, 'alpha_id' => 1, 'parent_id' => 1]);
            DB::connection($database->connection)->table('alpha')->where('id', 1)->update(['beta_id' => 1]);

            expect(DB::connection($database->connection)->table('alpha')->value('beta_id'))->toBe(1);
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

test('a custom migrations table records one batch per name', function () {
    $database = TestDatabase::fresh('sqlite');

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
    } finally {
        TestDatabase::dropAll([$database]);
    }
});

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

test('PostgreSQL creates extensions required by columns', function () {
    $database = TestDatabase::fresh('pgsql');

    try {
        $connection = DB::connection($database->connection);
        $statements = [];
        $connection->listen(function (QueryExecuted $query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $schema = new FakeSchema(function (): void {
            Schema::create('places', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->geometry('location');
                $table->geography('area');
                $table->vector('embedding', 3);
            });
        });

        app(Loader::class)->load($connection, $schema);

        expect($statements)->toContain('create extension if not exists "postgis"')
            ->and($statements)->toContain('create extension if not exists "vector"')
            ->and($connection->scalar("select count(*) from pg_extension where extname in ('postgis', 'vector')"))
            ->toBe(2)
            ->and(data_get(collect(Schema::connection($database->connection)->getColumns('places'))->firstWhere('name', 'embedding'), 'type_name'))
            ->toBe('vector');
    } finally {
        TestDatabase::dropAll([$database]);
    }
});

foreach (Engines::only('mysql', 'pgsql')->run as $engine) {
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

test('PostgreSQL read-write suffixes use the same connection for definitions and keys', function () {
    $database = TestDatabase::fresh('pgsql');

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

test('deferred keys retain an explicitly named secondary connection', function () {
    $databases = [];

    try {
        $a = $databases[] = TestDatabase::fresh('mysql', 'a');
        $b = $databases[] = TestDatabase::fresh('mysql', 'b');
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

test('nested loads preserve the outer deferred keys', function () {
    $database = TestDatabase::fresh('mysql');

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

test('PostgreSQL refuses a search path with no current schema', function () {
    $database = TestDatabase::fresh('pgsql');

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

foreach ($plan->skip as $engine => $reason) {
    test("{$engine}: loader integration")->skip($reason);
}
