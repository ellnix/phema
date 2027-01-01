<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Load\LoadBlueprint;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\FakeSchema;
use Phema\Tests\Support\TestDatabase;

final class LoaderBindingBlueprint extends Blueprint {}

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');

foreach ($plan->run as $engine) {
    test("{$engine}: failure rolls back where possible, records no names, and restores Blueprint", function () use ($engine) {
        $databases = [];

        try {
            $a = $databases[] = TestDatabase::fresh($engine, 'a');
            $b = $databases[] = TestDatabase::fresh($engine, 'b');
            $schema = new FakeSchema(function (): void {
                Schema::create('first', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
                Schema::create('second', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
                Schema::create('first', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
            }, ['2024_01_01_000000_first', '2024_01_01_000001_second']);

            expect(fn () => app(Loader::class)->load(DB::connection($a->connection), $schema))
                ->toThrow(LoadFailed::class, 'table [first]');

            $builder = Schema::connection($a->connection);
            $transactional = in_array($engine, ['sqlite', 'pgsql', 'sqlsrv'], true);

            expect($builder->hasTable('first'))->toBe(! $transactional)
                ->and($builder->hasTable('second'))->toBe(! $transactional)
                ->and($builder->hasTable('migrations'))->toBeFalse();

            if (! $transactional) {
                expect(fn () => app(Loader::class)->load(DB::connection($a->connection), $schema))
                    ->toThrow(LoadFailed::class, 'drops every table');
            }

            $blueprintClass = null;
            Schema::connection($b->connection)->create('later_command', function (Blueprint $table) use (&$blueprintClass): void {
                $blueprintClass = $table::class;
                $table->bigIncrements('id');
            });

            expect($blueprintClass)->toBe(Blueprint::class)
                ->and($blueprintClass)->not->toBe(LoadBlueprint::class);
        } finally {
            TestDatabase::dropAll($databases);
        }
    });
}

foreach (Engines::only('mysql', 'mariadb')->run as $engine) {
    test("{$engine}: a deferred key failure records no migration names", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $schema = new FakeSchema(function (): void {
                Schema::create('children', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('parent_id');
                    $table->foreign(['parent_id'], 'children_parent_id_foreign')->references(['id'])->on('missing_parents');
                });
            }, ['2024_01_01_000000_children']);

            expect(fn () => app(Loader::class)->load(DB::connection($database->connection), $schema))
                ->toThrow(LoadFailed::class);
            expect(Schema::connection($database->connection)->hasTable('migrations'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('sqlite', 'pgsql', 'sqlsrv')->run as $engine) {
    test("{$engine}: a purged connection object still rolls back", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $stale = DB::connection($database->connection);
            DB::purge($database->connection);
            $schema = new FakeSchema(function (): void {
                Schema::create('first', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
                Schema::create('first', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
            });

            expect(fn () => app(Loader::class)->load($stale, $schema))->toThrow(LoadFailed::class);
            expect(Schema::connection($database->connection)->hasTable('first'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('mysql', 'mariadb')->run as $engine) {
    test("{$engine}: migration names are logged atomically", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $schema = new FakeSchema(function (): void {
                Schema::create('examples', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
            }, ['2024_01_01_000000_valid', str_repeat('x', 300)]);

            expect(fn () => app(Loader::class)->load(DB::connection($database->connection), $schema))
                ->toThrow(LoadFailed::class, 'no partial name log was kept');
            expect(DB::connection($database->connection)->table('migrations')->count())->toBe(0);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('deferred keys from a failed definition are not retained', function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $failed = new FakeSchema(function (): void {
                Schema::create('ghost_parents', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
                Schema::create('ghost_children', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('parent_id');
                    $table->foreign(['parent_id'], 'ghost_children_parent_id_foreign')->references(['id'])->on('ghost_parents');
                });
                Schema::create('ghost_children', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
            });

            expect(fn () => app(Loader::class)->load(DB::connection($database->connection), $failed))
                ->toThrow(LoadFailed::class);

            $successful = new FakeSchema(function (): void {
                Schema::create('real_tables', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
            });
            app(Loader::class)->load(DB::connection($database->connection), $successful);

            expect(Schema::connection($database->connection)->hasTable('real_tables'))->toBeTrue()
                ->and(Schema::connection($database->connection)->hasTable('ghost_children'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('an earlier Blueprint binding is restored after a successful load', function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        $container = Container::getInstance();
        $container->offsetUnset(Blueprint::class);
        $factory = static function ($container, array $parameters): Blueprint {
            $connection = $parameters['connection'] ?? null;
            $table = $parameters['table'] ?? null;
            $callback = $parameters['callback'] ?? null;

            if (! $connection instanceof Connection || ! is_string($table) || ($callback !== null && ! $callback instanceof Closure)) {
                throw new RuntimeException('Invalid Blueprint parameters.');
            }

            return new LoaderBindingBlueprint($connection, $table, $callback);
        };
        $container->bind(Blueprint::class, $factory);

        try {
            $schema = new FakeSchema(function (): void {
                Schema::create('examples', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
            });

            app(Loader::class)->load(DB::connection($database->connection), $schema);

            $resolved = $container->make(Blueprint::class, [
                'connection' => DB::connection($database->connection),
                'table' => 'probe',
            ]);

            expect($resolved)->toBeInstanceOf(LoaderBindingBlueprint::class);

            $container->singleton(Blueprint::class, $factory);
            $anotherSchema = new FakeSchema(function (): void {
                Schema::create('shared_examples', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
            });
            app(Loader::class)->load(DB::connection($database->connection), $anotherSchema);

            expect($container->isShared(Blueprint::class))->toBeTrue();
        } finally {
            $container->offsetUnset(Blueprint::class);
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach ($plan->skip as $engine => $reason) {
    test("{$engine}: load failure integration")->skip($reason);
}
