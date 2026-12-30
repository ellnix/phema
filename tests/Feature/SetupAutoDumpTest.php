<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Phema\PhemaServiceProvider;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SetupApp;

uses(WithConsoleEvents::class);

// Only SQLite databases can be dumped so far.
foreach (Engines::only('sqlite')->run as $engine) {
    test('the setup commands dump once when pending migrations ran, and not otherwise', function (string $command, bool $pending) use ($engine) {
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
            config(['phema.schema_file' => $file, 'phema.auto_dump_on_migration' => true, 'phema.dumps_enabled' => true]);
            // The provider booted before this config, with auto-dump off.
            app()->register(PhemaServiceProvider::class, force: true);
            $dumps = 0;
            DB::listen(function ($query) use (&$dumps): void {
                // The SQLite inspector asks this once for every dump.
                if (str_contains($query->sql, "type in ('view', 'trigger')")) {
                    $dumps++;
                }
            });

            expect(Artisan::call($command))->toBe(0)
                ->and($dumps)->toBe($pending ? 1 : 0);

            if ($pending) {
                expect((string) file_get_contents($file))->toContain("Schema::create('later'")->toContain(SetupApp::PENDING);
            } else {
                expect((string) file_get_contents($file))->toBe($before);
            }
        });
    })->with(['phema:setup', 'phema:setup:fresh'])->with(['pending migrations' => true, 'nothing pending' => false]);
}
