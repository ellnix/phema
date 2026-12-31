<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Phema\Load\LoadBlueprint;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SetupApp;
use Phema\Tests\Support\TestDatabase;

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql');

/** A schema file whose definition() is the given code. */
function definitionFile(SetupApp $app, string $body): void
{
    config(['phema.schema_file' => $app->file('custom.php', <<<PHP
        <?php

        use Illuminate\Support\Facades\DB;
        use Illuminate\Support\Facades\Schema;

        return new class extends Phema\PhemaSchema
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

/** @return array{int, string} */
function fresh(TestDatabase $database): array
{
    $exit = Artisan::call('phema:setup:fresh', ['--database' => $database->connection]);

    return [$exit, Artisan::output()];
}

foreach ($plan->run as $engine) {
    test("{$engine}: phema:setup:fresh drops nothing for what the load would refuse in definition()", function (string $body, string $message) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($body, $message): void {
            $database = $app->database();
            SetupApp::precious($database);
            definitionFile($app, $body);

            [$exit, $output] = fresh($database);

            expect($exit)->toBe(1)
                ->and($output)->toContain($message)->toContain('Nothing was dropped.')
                ->and(str_contains($output, 'cannot roll back'))->toBeFalse()
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep')
                ->and(SetupApp::schema($database)->hasTable('first'))->toBeFalse();
        });
    })->with([
        'an expression, in a later table' => [
            <<<'PHP'
            Schema::create('first', fn ($table) => $table->id());
            Schema::create('second', fn ($table) => $table->string('value')->default(DB::raw("'a') --")));
            PHP,
            'table [second]',
        ],
        'a foreign key, added after the tables' => [
            <<<'PHP'
            Schema::create('first', fn ($table) => $table->id());
            Schema::create('second', function ($table) {
                $table->unsignedBigInteger('first_id');
                $table->foreign('first_id')->references('id')->on('first')->onDelete('cascade) --');
            });
            PHP,
            'table [second]',
        ],
        'a column added to a table' => [
            <<<'PHP'
            Schema::create('first', fn ($table) => $table->id());
            Schema::table('first', fn ($table) => $table->string('value')->default(DB::raw("'a') --")));
            PHP,
            'table [first]',
        ],
        'a foreign key that cannot be written' => [
            <<<'PHP'
            Schema::create('first', fn ($table) => $table->id());
            Schema::create('second', function ($table) {
                $table->unsignedBigInteger('first_id');
                $table->foreign('first_id')->references('id')->on(new stdClass);
            });
            PHP,
            'table [second]',
        ],
        'an exception of its own' => [
            "throw new LogicException('not today');",
            'Phema could not run the schema file: not today',
        ],
    ]);

    test("{$engine}: the queries of a schema file run once, on every connection", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database('a');
            $other = $app->database('b');
            SetupApp::precious($other);
            definitionFile($app, <<<PHP
                DB::connection('{$other->connection}')->table('precious')->insert(['value' => 'once']);
                DB::connection('{$other->connection}')->statement("insert into precious values ('statement')");
                DB::connection('{$other->connection}')->unprepared("insert into precious values ('unprepared')");
                DB::connection('{$other->connection}::write')->table('precious')->insert(['value' => 'written']);
                Schema::connection('{$other->connection}')->create('elsewhere', fn (\$table) => \$table->id());
                PHP);

            [$exit, $output] = fresh($database);

            expect($exit)->toBe(0)
                ->and($output)->not->toContain('could not be checked')
                ->and(SetupApp::table($other, 'precious')->count())->toBe(5)
                ->and(SetupApp::schema($other)->hasTable('elsewhere'))->toBeTrue();
        });
    });

    test("{$engine}: a schema file that needs an answer from the database loads, with a warning", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            definitionFile($app, <<<'PHP'
                Schema::create('first', fn ($table) => $table->id());

                if (! Schema::hasTable('first')) {
                    throw new LogicException('first is missing');
                }
                PHP);

            [$exit, $output] = fresh($database);

            expect($exit)->toBe(0)
                ->and($output)->toContain('could not be checked before the wipe')->toContain('first is missing')
                ->and(SetupApp::schema($database)->hasTable('first'))->toBeTrue();
        });
    });

    test("{$engine}: what definition() keeps on the schema object does not reach the load", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            config(['phema.schema_file' => $app->file('once.php', <<<'PHP'
                <?php

                return new class extends Phema\PhemaSchema
                {
                    private bool $ran = false;

                    public function definition(): void
                    {
                        if (! $this->ran) {
                            Illuminate\Support\Facades\Schema::create('first', fn ($table) => $table->id());
                        }

                        $this->ran = true;
                    }

                    public function migrations(): array
                    {
                        return [];
                    }
                };
                PHP)]);

            expect(fresh($database)[0])->toBe(0)
                ->and(SetupApp::schema($database)->hasTable('first'))->toBeTrue();
        });
    });

    test("{$engine}: a schema file may alter what it created", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            definitionFile($app, <<<'PHP'
                Schema::create('first', function ($table) {
                    $table->id();
                    $table->string('old');
                    $table->string('gone');
                });
                Schema::table('first', fn ($table) => $table->renameColumn('old', 'new'));
                Schema::table('first', fn ($table) => $table->string('new', 100)->change());
                Schema::table('first', fn ($table) => $table->dropColumn('gone'));
                Schema::rename('first', 'second');
                PHP);

            [$exit, $output] = fresh($database);

            expect($exit)->toBe(0)
                ->and($output)->not->toContain('could not be checked')
                ->and(SetupApp::schema($database)->getColumnListing('second'))->toBe(['id', 'new']);
        });
    });

    test("{$engine}: nothing of a refused dry run is left for the next load", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            definitionFile($app, <<<'PHP'
                Schema::create('second', function ($table) {
                    $table->unsignedBigInteger('first_id');
                    $table->foreign('first_id')->references('id')->on('never_made');
                });
                throw new LogicException('not today');
                PHP);
            expect(fresh($database)[0])->toBe(1);

            $pending = LoadBlueprint::suspendPending();
            LoadBlueprint::restorePending($pending);
            expect($pending->keys)->toBe([])->and($pending->dryRun)->toBeFalse();

            config(['phema.schema_file' => __DIR__.'/../Fixtures/load_schema.php']);

            expect(fresh($database)[0])->toBe(0);
        });
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('an extension that the load would create does not hide a later refusal', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            SetupApp::precious($database);
            definitionFile($app, <<<'PHP'
                Schema::create('first', fn ($table) => $table->geometry('place'));
                throw new LogicException('not today');
                PHP);

            [$exit, $output] = fresh($database);

            expect($exit)->toBe(1)
                ->and($output)->toContain('Nothing was dropped.')
                ->and(SetupApp::table($database, 'precious')->value('value'))->toBe('keep')
                ->and(SetupApp::table($database, 'pg_extension')->pluck('extname'))->not->toContain('postgis');
        });
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('a configured connection that cannot be made is not a reason to refuse', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            config(['database.connections.broken' => ['driver' => 'nothing']]);

            expect(fresh($database)[0])->toBe(0);
        });
    });
}
