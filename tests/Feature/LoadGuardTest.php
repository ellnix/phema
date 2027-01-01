<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');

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

            $exit = Artisan::call('phema:load', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('Phema will not load into a database')
                ->toContain('Use --force')
                ->and(str_contains($output, '#0'))->toBeFalse()
                ->and(DB::connection($database->connection)->table('owners')->value('value'))->toBe('keep')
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
            Schema::connection($database->connection)->create('already_there', function (Blueprint $table): void {
                $table->bigIncrements('id');
            });

            $exit = Artisan::call('phema:load', [
                '--database' => $database->connection,
                '--force' => true,
            ]);
            $output = Artisan::output();

            $rows = DB::connection($database->connection)->table('migrations')
                ->orderBy('batch')->orderBy('migration')->get(['migration', 'batch'])
                // pdo_sqlsrv gives numbers as strings.
                ->map(fn (object $row): array => ['migration' => data_get($row, 'migration'), 'batch' => is_numeric($batch = data_get($row, 'batch')) ? (int) $batch : $batch])->all();

            expect($exit)->toBe(0)
                ->and($output)->toContain('load_schema.php')
                ->toContain('2 tables created and 1 migration recorded')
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

    test("{$engine}: an empty database loads without --force despite neighbouring tables", function () use ($engine) {
        $databases = [];

        try {
            $target = $databases[] = TestDatabase::fresh($engine, 'a');
            $neighbour = $databases[] = TestDatabase::fresh($engine, 'b');
            config(['phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php']);
            Schema::connection($neighbour->connection)->create('neighbour_table', function (Blueprint $table): void {
                $table->bigIncrements('id');
            });

            if ($engine === 'pgsql') {
                DB::connection($target->connection)->statement('create schema other_schema');
                DB::connection($target->connection)->statement('create table other_schema.neighbour_table (id integer primary key)');
            }

            $exit = Artisan::call('phema:load', ['--database' => $target->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(0)
                ->and($output)->toContain('load_schema.php')
                ->toContain('2 tables created and 2 migrations recorded')
                ->and(Schema::connection($target->connection)->hasTable('load_parents'))->toBeTrue()
                ->and(Schema::connection($target->connection)->hasTable('neighbour_table'))->toBeFalse();
        } finally {
            TestDatabase::dropAll($databases);
        }
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('a view alone does not block phema:load', function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            config(['phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php']);
            DB::connection($database->connection)->statement('create view lone_view as select 1 as value');

            expect(Artisan::call('phema:load', ['--database' => $database->connection]))->toBe(0)
                ->and(Schema::connection($database->connection)->hasTable('load_parents'))->toBeTrue();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('PostgreSQL extension-owned tables do not block phema:load', function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            config(['phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php']);
            DB::connection($database->connection)->statement('create extension if not exists postgis');

            expect(Artisan::call('phema:load', ['--database' => $database->connection]))->toBe(0)
                ->and(Schema::connection($database->connection)->hasTable('load_parents'))->toBeTrue();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('phema:load reports a null PostgreSQL current schema', function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            config(['phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php']);
            DB::connection($database->connection)->statement('set session search_path to phema_missing_schema');

            $exit = Artisan::call('phema:load', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('current_schema() is null')
                ->and(str_contains($output, '#0'))->toBeFalse();
            expect(Schema::connection($database->connection)->hasTable('load_parents'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('--force reports unprefixed tables and leaves them untouched', function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            config([
                'phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php',
                "database.connections.{$database->connection}.prefix" => 'tenant_',
            ]);
            DB::purge($database->connection);
            DB::connection($database->connection)->statement('create table other_owners (id integer primary key)');
            DB::connection($database->connection)->insert('insert into other_owners (id) values (1)');

            $exit = Artisan::call('phema:load', [
                '--database' => $database->connection,
                '--force' => true,
            ]);
            $output = Artisan::output();

            expect($exit)->toBe(0);
            expect($output)->toContain('Left 1 table without the [tenant_] prefix untouched.')
                ->and(DB::connection($database->connection)->scalar('select count(*) from other_owners'))->toBe(1)
                ->and(Schema::connection($database->connection)->hasTable('load_parents'))->toBeTrue();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('a missing schema file is a plain command error', function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            config(['phema.schema_file' => __DIR__.'/../Fixtures/does_not_exist.php']);

            $exit = Artisan::call('phema:load', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('is missing or is not a file')
                ->and(str_contains($output, '#0'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });

    test('a schema file returning something else is a plain command error', function () use ($engine) {
        $database = TestDatabase::fresh($engine);
        $files = new Filesystem;
        $path = tempnam(sys_get_temp_dir(), 'phema_invalid_schema_');

        if ($path === false) {
            throw new RuntimeException('Could not create the invalid schema fixture.');
        }

        try {
            $files->put($path, '<?php return new stdClass;');
            config(['phema.schema_file' => $path]);

            $exit = Artisan::call('phema:load', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('must return an instance of')
                ->and(str_contains($output, '#0'))->toBeFalse();
        } finally {
            $files->delete($path);
            TestDatabase::dropAll([$database]);
        }
    });

    test('a failed load is a plain command error', function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            config(['phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php']);
            Schema::connection($database->connection)->create('load_parents', function (Blueprint $table): void {
                $table->bigIncrements('id');
            });

            $exit = Artisan::call('phema:load', [
                '--database' => $database->connection,
                '--force' => true,
            ]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('Phema could not load table [load_parents]')
                ->and(str_contains($output, '#0'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });

    test('an error in the schema file\'s own code is not hidden behind a plain message', function () use ($engine) {
        $database = TestDatabase::fresh($engine);
        $path = tempnam(sys_get_temp_dir(), 'phema_throwing_schema_');

        if ($path === false) {
            throw new RuntimeException('Could not create the schema fixture.');
        }

        try {
            file_put_contents($path, <<<'PHP'
                <?php

                return new class extends Phema\PhemaSchema
                {
                    public function definition(): void
                    {
                        throw new RuntimeException('Written by the user.');
                    }

                    public function migrations(): array
                    {
                        return [];
                    }
                };
                PHP);
            config(['phema.schema_file' => $path]);

            expect(fn () => Artisan::call('phema:load', ['--database' => $database->connection]))
                ->toThrow(RuntimeException::class, 'Written by the user.');
        } finally {
            unlink($path);
            TestDatabase::dropAll([$database]);
        }
    });

    test('the guard names only the first few tables and reports the total', function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            config(['phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php']);

            foreach (['table_01', 'table_02', 'table_03', 'table_04'] as $name) {
                Schema::connection($database->connection)->create($name, function (Blueprint $table): void {
                    $table->bigIncrements('id');
                });
            }

            $exit = Artisan::call('phema:load', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('4 tables')
                ->toContain('...')
                ->and(str_contains($output, 'table_04'))->toBeFalse();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('without --database it loads into the current default connection', function () use ($engine) {
        $databases = [];

        try {
            $first = $databases[] = TestDatabase::fresh($engine, 'a');
            $second = $databases[] = TestDatabase::fresh($engine, 'b');
            config(['phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php']);

            // Laravel 12's migrator keeps the default it saw here.
            DB::setDefaultConnection($first->connection);
            app(Migrator::class)->usingConnection($second->connection, fn (): bool => true);
            DB::setDefaultConnection($second->connection);

            expect(Artisan::call('phema:load'))->toBe(0)
                ->and(Schema::connection($second->connection)->hasTable('load_parents'))->toBeTrue()
                ->and(Schema::connection($first->connection)->hasTable('load_parents'))->toBeFalse();
        } finally {
            TestDatabase::dropAll($databases);
        }
    });

    test('a schema file with a syntax error is a plain command error', function () use ($engine) {
        $database = TestDatabase::fresh($engine);
        $path = tempnam(sys_get_temp_dir(), 'phema_conflict_');

        if ($path === false) {
            throw new RuntimeException('Could not create the invalid schema fixture.');
        }

        try {
            file_put_contents($path, "<?php\n<<<<<<< HEAD\nreturn 1;\n");
            config(['phema.schema_file' => $path]);

            $exit = Artisan::call('phema:load', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(1)
                ->and($output)->toContain('is not valid PHP')
                ->toContain('on line 2')
                ->and(str_contains($output, '#0'))->toBeFalse();
        } finally {
            unlink($path);
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('a migrations table in another schema does not change the number of created tables', function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            config([
                'phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php',
                'database.migrations' => ['table' => 'app.migs', 'update_date_on_publish' => true],
            ]);
            app()->forgetInstance('migration.repository');
            app()->forgetInstance('migrator');
            DB::connection($database->connection)->statement('create schema app');

            $exit = Artisan::call('phema:load', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($output)->toContain('2 tables created and 2 migrations recorded')
                ->and($exit)->toBe(0)
                ->and(DB::connection($database->connection)->table('app.migs')->count())->toBe(2);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach ($plan->skip as $engine => $reason) {
    test("{$engine}: phema:load guard")->skip($reason);
}
