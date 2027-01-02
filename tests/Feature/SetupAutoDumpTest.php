<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Phema\PhemaServiceProvider;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SetupApp;

uses(WithConsoleEvents::class);

/** Turns auto-dump on for the file and counts the dumps that read the database. */
function autoDumps(string $file): stdClass
{
    config(['phema.schema_file' => $file, 'phema.auto_dump_on_migration' => true, 'phema.dumps_enabled' => true]);
    // The provider booted before this config, with auto-dump off.
    app()->register(PhemaServiceProvider::class, force: true);
    $dumps = (object) ['count' => 0];
    DB::listen(function ($query) use ($dumps): void {
        // What the inspector asks once for every dump.
        if (str_contains($query->sql, "type in ('view', 'trigger')") || str_contains($query->sql, "is_member('db_owner')")) {
            $dumps->count++;
        }
    });

    return $dumps;
}

// One engine that wipes with db:wipe, and the one that does not.
$plan = Engines::only('sqlite', 'sqlsrv');

foreach ($plan->run as $engine) {
    test("{$engine}: the setup commands dump once when pending migrations ran, and not otherwise", function (string $command, bool $pending) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($command, $pending): void {
            $database = $app->database();
            $app->default($database);
            $recorded = $pending ? '' : "'".SetupApp::PENDING."'";
            $file = $app->file('schema.php', <<<PHP
                <?php

                return new class extends Phema\\PhemaSchema
                {
                    public function definition(): void
                    {
                        Illuminate\\Support\\Facades\\Schema::create('loaded', function (\$table) {
                            \$table->increments('id');
                        });
                    }

                    public function migrations(): array
                    {
                        return [{$recorded}];
                    }
                };
                PHP);
            $before = (string) file_get_contents($file);
            $dumps = autoDumps($file);

            expect(Artisan::call($command))->toBe(0)
                ->and($dumps->count)->toBe($pending ? 1 : 0);

            if ($pending) {
                expect((string) file_get_contents($file))->toContain("Schema::create('later'")->toContain(SetupApp::PENDING);
            } else {
                expect((string) file_get_contents($file))->toBe($before);
            }
        });
    })->with(['phema:setup', 'phema:setup:fresh'])->with(['pending migrations' => true, 'nothing pending' => false]);

    test("{$engine}: the setup commands dump nothing and say so when a pending migration fails", function (string $command) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($command): void {
            $database = $app->database();
            $app->default($database);
            // Runs after the pending one that succeeds, so the database no longer matches the file.
            $app->file('migrations/2024_03_01_000000_broken.php', <<<'PHP'
                <?php

                return new class extends Illuminate\Database\Migrations\Migration
                {
                    public function up(): void
                    {
                        throw new RuntimeException('Broken migration.');
                    }
                };
                PHP);
            $file = $app->file('schema.php', (string) file_get_contents(__DIR__.'/../Fixtures/load_schema.php'));
            $before = (string) file_get_contents($file);
            $dumps = autoDumps($file);

            // phema:setup lets the exception through; setup:fresh renders it to say what was lost.
            try {
                expect(Artisan::call($command))->toBe(1);
            } catch (RuntimeException $error) {
                expect($error->getMessage())->toBe('Broken migration.');
            }

            expect(SetupApp::schema($database)->hasTable('later'))->toBeTrue()
                ->and(Artisan::output())->toContain('The schema file was not updated')
                ->and($dumps->count)->toBe(0)
                ->and((string) file_get_contents($file))->toBe($before);
        });
    })->with(['phema:setup', 'phema:setup:fresh']);
}
