<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Load\DatabaseNotEmpty;
use Phema\Load\LoadFailed;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql');

foreach ($plan->run as $engine) {
    test("{$engine}: phema:load refuses a non-empty database and changes nothing", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            config(['phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php']);
            Schema::connection($database->connection)->create('owners', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->string('value');
            });
            DB::connection($database->connection)->table('owners')->insert(['value' => 'keep']);

            expect(fn () => Artisan::call('phema:load', ['--database' => $database->connection]))
                ->toThrow(DatabaseNotEmpty::class, '--force');

            expect(DB::connection($database->connection)->table('owners')->value('value'))->toBe('keep')
                ->and(Schema::connection($database->connection)->hasTable('load_parents'))->toBeFalse()
                ->and(Schema::connection($database->connection)->hasTable('migrations'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });

    test("{$engine}: --force loads on the selected connection without duplicate names", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            config(['phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php']);
            $migrator = app(Migrator::class);
            $migrator->usingConnection($database->connection, function () use ($migrator): void {
                $repository = $migrator->getRepository();
                $repository->createRepository();
                $repository->log('2024_01_01_000000_old', 7);
                $repository->log('2024_01_01_000001_m1', 3);
            });

            $exit = Artisan::call('phema:load', [
                '--database' => $database->connection,
                '--force' => true,
            ]);

            $rows = DB::connection($database->connection)->table('migrations')
                ->orderBy('batch')->orderBy('migration')->get(['migration', 'batch'])
                ->map(fn (object $row): array => (array) $row)->all();

            expect($exit)->toBe(0)
                ->and(Schema::connection($database->connection)->hasTable('load_parents'))->toBeTrue()
                ->and(Schema::connection($database->connection)->getForeignKeys('load_children'))->toHaveCount(1)
                ->and($rows)->toBe([
                    ['migration' => '2024_01_01_000001_m1', 'batch' => 3],
                    ['migration' => '2024_01_01_000000_old', 'batch' => 7],
                    ['migration' => '2024_01_01_000002_m2', 'batch' => 8],
                ]);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

test('a view alone does not block phema:load', function () {
    $database = TestDatabase::fresh('sqlite');

    try {
        config(['phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php']);
        DB::connection($database->connection)->statement('create view lone_view as select 1 as value');

        expect(Artisan::call('phema:load', ['--database' => $database->connection]))->toBe(0)
            ->and(Schema::connection($database->connection)->hasTable('load_parents'))->toBeTrue();
    } finally {
        TestDatabase::dropAll([$database]);
    }
});

test('PostgreSQL extension-owned tables do not block phema:load', function () {
    $database = TestDatabase::fresh('pgsql');

    try {
        config(['phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php']);
        DB::connection($database->connection)->statement('create extension if not exists postgis');

        expect(Artisan::call('phema:load', ['--database' => $database->connection]))->toBe(0)
            ->and(Schema::connection($database->connection)->hasTable('load_parents'))->toBeTrue();
    } finally {
        TestDatabase::dropAll([$database]);
    }
});

test('phema:load reports a null PostgreSQL current schema', function () {
    $database = TestDatabase::fresh('pgsql');

    try {
        config(['phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php']);
        DB::connection($database->connection)->statement('set session search_path to phema_missing_schema');

        expect(fn () => Artisan::call('phema:load', ['--database' => $database->connection]))
            ->toThrow(LoadFailed::class, 'current_schema() is null');
        expect(Schema::connection($database->connection)->hasTable('load_parents'))->toBeFalse();
    } finally {
        TestDatabase::dropAll([$database]);
    }
});

test('--force reports unprefixed tables and leaves them untouched', function () {
    $database = TestDatabase::fresh('sqlite');

    try {
        config([
            'phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php',
            "database.connections.{$database->connection}.prefix" => 'tenant_',
        ]);
        DB::purge($database->connection);
        DB::connection($database->connection)->statement('create table other_owners (id integer primary key)');
        DB::connection($database->connection)->insert('insert into other_owners (id) values (1)');

        expect(Artisan::call('phema:load', [
            '--database' => $database->connection,
            '--force' => true,
        ]))->toBe(0);
        expect(Artisan::output())->toContain('Left 1 tables without the [tenant_] prefix untouched.')
            ->and(DB::connection($database->connection)->scalar('select count(*) from other_owners'))->toBe(1)
            ->and(Schema::connection($database->connection)->hasTable('load_parents'))->toBeTrue();
    } finally {
        TestDatabase::dropAll([$database]);
    }
});

foreach ($plan->skip as $engine => $reason) {
    test("{$engine}: phema:load guard")->skip($reason);
}
