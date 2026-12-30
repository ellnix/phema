<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Config\Repository;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\DatabaseRefreshed;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\SchemaLoaded;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Phema\Dump\Dumper;
use Phema\PhemaServiceProvider;
use Phema\Tests\Support\BreakableConfig;
use Phema\Tests\Support\CommandRunningSeeder;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\FailingExceptionHandler;
use Phema\Tests\Support\RebuildCommand;
use Phema\Tests\Support\TestDatabase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;

/*
 * Every case runs the real artisan commands and counts the dumps that read
 * the database.
 */
uses(WithConsoleEvents::class);

/** A migration that creates the table. */
function creates(string $table): string
{
    return "Schema::create('{$table}', fn (\$t) => \$t->increments('id'));";
}

/**
 * @param  Closure(MigrationRun): void  $test
 * @param  array<string, mixed>  $config
 */
function autoDumping(Closure $test, array $config = []): void
{
    $run = new MigrationRun;

    try {
        config(array_replace([
            'phema.schema_file' => $run->directory.'/schema.php',
            'phema.auto_dump_on_migration' => true,
            'phema.dumps_enabled' => true,
            'database.default' => $run->default->connection,
        ], $config));
        // The provider booted before this config, with auto-dump off.
        app()->register(PhemaServiceProvider::class, force: true);
        DB::listen(function ($query) use ($run): void {
            // The SQLite inspector asks this once for every dump.
            if (str_contains($query->sql, "type in ('view', 'trigger')")) {
                $run->dumps++;
            }
        });

        $test($run);
    } finally {
        (new Filesystem)->deleteDirectory($run->directory);
        TestDatabase::dropAll([$run->default, $run->other]);
    }
}

final class MigrationRun
{
    public readonly TestDatabase $default;

    public readonly TestDatabase $other;

    public readonly string $directory;

    public int $dumps = 0;

    public function __construct()
    {
        $this->default = TestDatabase::fresh('sqlite', 'a');
        $this->other = TestDatabase::fresh('sqlite', 'b');
        // A new path every time: the migrator remembers the files it has required.
        $this->directory = sys_get_temp_dir().'/'.uniqid($this->default->name.'.autodump.');
        mkdir($this->directory.'/migrations', recursive: true);
    }

    public function migration(string $name, string $up, string $down = ''): void
    {
        file_put_contents("{$this->directory}/migrations/2024_01_01_{$name}.php", <<<PHP
            <?php

            use Illuminate\\Database\\Migrations\\Migration;
            use Illuminate\\Support\\Facades\\Artisan;
            use Illuminate\\Support\\Facades\\DB;
            use Illuminate\\Support\\Facades\\Schema;

            return new class extends Migration
            {
                public function up(): void { {$up} }
                public function down(): void { {$down} }
            };
            PHP);
    }

    /**
     * @param  array<mixed>  $options
     * @return array{int, string, int} Exit code, output, and the number of dumps.
     */
    public function artisan(string $command, array $options = []): array
    {
        $before = $this->dumps;
        // A buffer of our own: Artisan::output() would be that of a command run inside this one.
        $output = new BufferedOutput;
        $exit = Artisan::call($command, $options + ['--path' => $this->directory.'/migrations', '--realpath' => true], $output);

        return [$exit, $output->fetch(), $this->dumps - $before];
    }

    public function file(): ?string
    {
        $path = $this->directory.'/schema.php';

        return is_file($path) ? (string) file_get_contents($path) : null;
    }
}

it('dumps once after migrate, and says which file it wrote', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'), "Schema::drop('posts');");

        [$exit, $output, $dumps] = $run->artisan('migrate');

        expect([$exit, $dumps])->toBe([0, 1])
            ->and($output)->toContain("Schema dumped to [{$run->directory}/schema.php].")
            ->and($run->file())->toContain("Schema::create('posts'")->toContain('2024_01_01_000001_posts');
    });
});

it('does not dump when there was nothing to migrate or it only pretended', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));

        [, , $pretended] = $run->artisan('migrate', ['--pretend' => true]);
        $run->artisan('migrate');
        [, , $nothing] = $run->artisan('migrate');

        expect([$pretended, $nothing])->toBe([0, 0]);
    });
});

it('dumps once after each command that changes the database', function (string $command) {
    autoDumping(function (MigrationRun $run) use ($command): void {
        $run->migration('000001_posts', creates('posts'), "Schema::drop('posts');");
        $run->artisan('migrate');

        [$exit, , $dumps] = $run->artisan($command);

        expect([$exit, $dumps])->toBe([0, 1]);
    });
})->with(['migrate:rollback', 'migrate:reset', 'migrate:refresh', 'migrate:fresh']);

it('writes the state at the end of migrate:refresh, never the empty one in between', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'), "Schema::drop('posts');");
        $run->artisan('migrate');

        [, $output, $dumps] = $run->artisan('migrate:refresh');

        // One dump, and it found the file as it already was.
        expect($dumps)->toBe(1)
            ->and($output)->not->toContain('Schema dumped')
            ->and($run->file())->toContain("Schema::create('posts'");
    });
});

it('dumps after migrate:fresh and migrate:refresh with no migrations to run', function (string $command) {
    autoDumping(function (MigrationRun $run) use ($command): void {
        $run->migration('000001_posts', creates('posts'), "Schema::drop('posts');");
        $run->artisan('migrate');
        unlink($run->directory.'/migrations/2024_01_01_000001_posts.php');

        [, , $dumps] = $run->artisan($command);

        expect($dumps)->toBe(1);
    });
})->with(['migrate:fresh', 'migrate:refresh']);

it('does not dump when a migration fails, and keeps no note for the next command', function (string $command) {
    autoDumping(function (MigrationRun $run) use ($command): void {
        $run->migration('000001_posts', creates('posts'), "Schema::drop('posts');");
        $run->artisan('migrate');
        $old = $run->file();
        $run->migration('000002_comments', creates('comments'), "Schema::drop('comments');");
        $run->migration('000003_broken', "DB::statement('nonsense');");

        $before = $run->dumps;
        expect(fn () => $run->artisan($command))->toThrow(QueryException::class);

        unlink($run->directory.'/migrations/2024_01_01_000003_broken.php');
        // Runs no migration, so only a note left behind could make it dump.
        $run->artisan('migrate:status');

        expect($run->dumps)->toBe($before)->and($run->file())->toBe($old);
    });
})->with(['migrate', 'migrate:refresh', 'migrate:fresh']);

it('follows the settings as they are when the command ends', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));
        config(['phema.dumps_enabled' => false]);

        [$exit, , $dumps] = $run->artisan('migrate');

        expect([$exit, $dumps])->toBe([0, 0]);
    });
});

it('does not dump for another connection', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));

        [$exit, , $migrated] = $run->artisan('migrate', ['--database' => $run->other->connection]);
        [, , $fresh] = $run->artisan('migrate:fresh', ['--database' => $run->other->connection]);

        expect([$exit, $migrated, $fresh])->toBe([0, 0, 0])->and($run->file())->toBeNull();
    });
});

it('takes a ::direct or ::write name for the connection itself', function (string $suffix) {
    autoDumping(function (MigrationRun $run) use ($suffix): void {
        $run->migration('000001_posts', creates('posts'));
        $name = $run->default->connection.$suffix;

        [, , $migrated] = $run->artisan('migrate', ['--database' => $name]);
        [, , $fresh] = $run->artisan('migrate:fresh', ['--database' => $name]);

        expect([$migrated, $fresh])->toBe([1, 1]);
    });
    // Only Laravel 13 knows "::direct".
})->with(version_compare((string) InstalledVersions::getVersion('laravel/framework'), '13.0.0', '>=') ? ['::write', '::direct'] : ['::write']);

it('dumps when the connection has a direct one of its own, which Laravel 13 migrates on', function () {
    autoDumping(function (MigrationRun $run): void {
        $name = $run->default->connection;
        config(["database.connections.{$name}.direct" => ['foreign_key_constraints' => true]]);
        DB::purge($name);
        $run->migration('000001_posts', creates('posts'));

        [, , $migrated] = $run->artisan('migrate');
        [, , $fresh] = $run->artisan('migrate:fresh');

        expect([$migrated, $fresh])->toBe([1, 1]);
    });
});

it('keeps the old file and the exit code when the database cannot be described', /** @param array<string, mixed> $options */ function (array $options) {
    autoDumping(function (MigrationRun $run) use ($options): void {
        $run->migration('000001_posts', creates('posts'));
        $run->artisan('migrate');
        $old = $run->file();
        $run->migration('000002_report', "DB::statement('create view report as select 1');");

        [$exit, $output] = $run->artisan('migrate', $options);

        expect($exit)->toBe(0)
            ->and($output)->toContain('Phema could not update the schema file; run phema:dump once this is solved.')
            ->and($output)->toContain('view:report   views are not supported')
            ->and($run->file())->toBe($old);
    });
})->with([
    'as usual' => [[]],
    'with --quiet' => [['--quiet' => true]],
]);

it('warns about any other failure and keeps the exit code', function (string $setting, string $message) {
    autoDumping(function (MigrationRun $run) use ($setting, $message): void {
        config(['phema.ignore' => $setting]);
        $run->migration('000001_posts', creates('posts'));

        [$exit, $output] = $run->artisan('migrate');

        expect($exit)->toBe(0)
            ->and($output)->toContain('Phema could not update the schema file; run phema:dump once this is solved.')
            ->and($output)->toContain($message);
    });
})->with([['table:x', 'must be a list of strings']]);

it('reports a setting that is neither on nor off after migrating', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));

        [$exit, $output, $dumps] = $run->artisan('migrate');

        expect([$exit, $dumps])->toBe([0, 0])
            ->and($output)->toContain('The [phema.auto_dump_on_migration] configuration value must be true or false.');
    }, ['phema.auto_dump_on_migration' => 'sometimes']);
});

it('listens for nothing when a setting is off', function (string $key) {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));

        [$exit, , $dumps] = $run->artisan('migrate');

        expect([$exit, $dumps])->toBe([0, 0])
            ->and(Event::hasListeners(MigrationsEnded::class))->toBeFalse();
    }, [$key => 'off']);
})->with(['phema.auto_dump_on_migration', 'phema.dumps_enabled']);

it('dumps once, after the outer command, when one command runs another', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'), "Artisan::call('migrate:status'); Schema::drop('posts');");
        $run->artisan('migrate');
        // Rolls back with a command of its own in the middle of it.
        $run->migration('000002_comments', creates('comments')."Artisan::call('migrate:status');", "Schema::drop('comments');");

        [, $output, $dumps] = $run->artisan('migrate:refresh');

        expect($dumps)->toBe(1)->and($output)->toContain('Schema dumped');
    });
});

it('writes to the command that ran when one runs inside it after the migrations', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));

        [$exit, $output, $dumps] = $run->artisan('migrate', ['--seed' => true, '--seeder' => CommandRunningSeeder::class]);

        expect([$exit, $dumps])->toBe([0, 1])->and($output)->toContain('Schema dumped');
    });
});

/**
 * A command of the application's own, which the test runs like any other.
 *
 * @param  Closure(): void  $body
 * @return array{int, string, int}
 */
function command(MigrationRun $run, Closure $body): array
{
    // Added to the console application there is: the test may have run a command already.
    app(Kernel::class)->registerCommand(new ClosureCommand('app:task {--path=} {--realpath}', $body));

    return $run->artisan('app:task');
}

/** @return array<string, mixed> */
function migratingFrom(MigrationRun $run, string $connection): array
{
    return ['--database' => $connection, '--path' => $run->directory.'/migrations', '--realpath' => true];
}

it('does not dump the empty database when migrate:refresh fails between its halves', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'), "Schema::drop('posts');");
        $run->artisan('migrate');
        $old = $run->file();
        $fail = true;
        // After the reset, before the migrator starts again.
        Event::listen(MigrationsEnded::class, function (MigrationsEnded $event) use (&$fail): void {
            if ($fail && $event->method === 'down') {
                $fail = false;

                throw new RuntimeException('between the halves');
            }
        });
        $before = $run->dumps;

        expect(fn () => $run->artisan('migrate:refresh'))->toThrow(RuntimeException::class, 'between the halves')
            ->and($run->dumps)->toBe($before)
            ->and($run->file())->toBe($old);
    });
});

it('keeps its note when another connection is migrated after the default one', function (string $how) {
    autoDumping(function (MigrationRun $run) use ($how): void {
        $run->migration('000001_posts', creates('posts'), "Schema::drop('posts');");

        [, , $dumps] = command($run, function () use ($run, $how): void {
            foreach ([$run->default, $run->other] as $database) {
                if ($how === 'Artisan::call()') {
                    Artisan::call('migrate', migratingFrom($run, $database->connection));

                    continue;
                }

                app('migrator')->usingConnection($database->connection, function () use ($run): void {
                    app('migrator')->getRepository()->createRepository();
                    app('migrator')->run([$run->directory.'/migrations']);
                });
            }
        });

        expect($dumps)->toBe(1)->and($run->file())->toContain("Schema::create('posts'");
    });
})->with(['Artisan::call()', 'the migrator run twice']);

it('does not dump a database that is not the one the command started with', function (string $redirect) {
    autoDumping(function (MigrationRun $run) use ($redirect): void {
        $run->migration('000001_posts', creates('posts'), "Schema::drop('posts');");

        [$exit, , $dumps] = command($run, function () use ($run, $redirect): void {
            $name = $run->default->connection;

            if ($redirect === 'another default') {
                $name = $run->other->connection;
                DB::setDefaultConnection($name);
            } else {
                config(["database.connections.{$name}" => config("database.connections.{$run->other->connection}")]);
                DB::purge($name);
            }

            Artisan::call('migrate', migratingFrom($run, $name));
        });

        expect([$exit, $dumps])->toBe([0, 0])->and($run->file())->toBeNull();
    });
})->with(['another default', 'the default name pointed elsewhere']);

it('does not dump when the default name points elsewhere by the time the command ends', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));

        [, $output, $dumps] = command($run, function () use ($run): void {
            $name = $run->default->connection;
            app('migrator')->usingConnection($name, function () use ($run): void {
                app('migrator')->getRepository()->createRepository();
                app('migrator')->run([$run->directory.'/migrations']);
            });
            config(["database.connections.{$name}" => config("database.connections.{$run->other->connection}")]);
            DB::purge($name);
        });

        expect($dumps)->toBe(0)
            ->and($output)->toContain("The schema file was not updated because the connection [{$run->default->connection}] points to another database now; run phema:dump.")
            ->and($run->file())->toBeNull();
    });
});

it('does not take a migrator set to another connection for the default one', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));

        [, , $dumps] = command($run, function () use ($run): void {
            $migrator = app('migrator');
            $migrator->setConnection($run->other->connection);
            DB::setDefaultConnection($run->default->connection);
            $migrator->getRepository()->createRepository();
            $migrator->run([$run->directory.'/migrations']);
        });

        expect($dumps)->toBe(0);
    });
});

it('leaves a migration inside another command to the end of that command', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));
        $during = null;

        [, $output, $dumps] = command($run, function () use ($run, &$during): void {
            Artisan::call('migrate', migratingFrom($run, $run->default->connection));
            // A worker or tinker would still be running here: a documented limit.
            $during = $run->file();
        });

        expect($during)->toBeNull()
            ->and($dumps)->toBe(1)
            ->and($output)->toContain('Schema dumped')
            ->and($run->file())->toContain("Schema::create('posts'");
    });
});

it('does not dump what a failed migration left, although a command inside it succeeded', function () {
    autoDumping(function (MigrationRun $run): void {
        $path = var_export($run->directory.'/inner', true);
        mkdir($run->directory.'/inner');
        file_put_contents($run->directory.'/inner/2024_01_02_000000_inner.php', '<?php return new class extends Illuminate\\Database\\Migrations\\Migration { public function up(): void {} };');
        $run->migration('000001_broken', creates('half')."Artisan::call('migrate', ['--path' => {$path}, '--realpath' => true]); DB::statement('nonsense');");

        expect(fn () => $run->artisan('migrate'))->toThrow(QueryException::class)
            ->and($run->dumps)->toBe(0)
            ->and($run->file())->toBeNull();
    });
});

it('lets the outer run dump what a migration inside it did', function () {
    autoDumping(function (MigrationRun $run): void {
        $path = var_export($run->directory.'/inner', true);
        mkdir($run->directory.'/inner');
        file_put_contents($run->directory.'/inner/2024_01_02_000000_inner.php', "<?php return new class extends Illuminate\\Database\\Migrations\\Migration { public function up(): void { Illuminate\\Support\\Facades\\Schema::create('inner', fn (\$t) => \$t->increments('id')); } };");
        $run->migration('000001_outer', "Artisan::call('migrate', ['--path' => {$path}, '--realpath' => true]);".creates('outer'));

        [, $output, $dumps] = $run->artisan('migrate');

        expect($dumps)->toBe(1)
            ->and($output)->toContain('Schema dumped')
            ->and($run->file())->toContain("Schema::create('inner'")->toContain("Schema::create('outer'");
    });
});

it('dumps after a schema:dump file was loaded and nothing was left to migrate', function () {
    autoDumping(function (MigrationRun $run): void {
        [, , $dumps] = command($run, function (): void {
            // As migrate does after loading database/schema/*.sql.
            DB::statement('create table loaded (id integer primary key autoincrement not null)');
            event(new SchemaLoaded(DB::connection(), 'schema.sql'));
        });

        expect($dumps)->toBe(1)->and($run->file())->toContain("Schema::create('loaded'");
    });
});

it('lists what "ignore" left out when the file changed', function () {
    autoDumping(function (MigrationRun $run): void {
        config(['phema.ignore' => ['table:comments']]);
        $run->migration('000001_posts', creates('posts').creates('comments'));

        [, $output] = $run->artisan('migrate');

        expect($output)->toContain("Left out by \"ignore\":\n  table:comments");
    });
});

it('writes to the error output, leaving what a command prints alone', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));
        $output = new class extends BufferedOutput implements ConsoleOutputInterface
        {
            public BufferedOutput $errors;

            public function getErrorOutput(): OutputInterface
            {
                return $this->errors ??= new BufferedOutput;
            }

            public function setErrorOutput(OutputInterface $error): void {}

            public function section(): ConsoleSectionOutput
            {
                throw new LogicException('Not used.');
            }
        };

        Artisan::call('migrate', migratingFrom($run, $run->default->connection), $output);

        expect($output->fetch())->not->toContain('Schema dumped')
            ->and($output->getErrorOutput() instanceof BufferedOutput ? $output->getErrorOutput()->fetch() : '')->toContain('Schema dumped');
    });
});

it('warns about an Error too, with the message as it is', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));
        DB::listen(function ($query): void {
            if (str_contains($query->sql, "type in ('view', 'trigger')")) {
                throw new Error('broke <info>here</info>');
            }
        });

        [$exit, $output] = $run->artisan('migrate');

        expect($exit)->toBe(0)
            ->and($output)->toContain('Phema could not update the schema file; run phema:dump once this is solved.')
            ->and($output)->toContain('broke <info>here</info>');
    });
});

it('listens for nothing outside the console', function () {
    autoDumping(function (): void {
        Event::forget(MigrationsEnded::class);
        (new ReflectionProperty(Application::class, 'isRunningInConsole'))->setValue(app(), false);
        app()->register(PhemaServiceProvider::class, force: true);

        expect(Event::hasListeners(MigrationsEnded::class))->toBeFalse();
    });
});

it('does not dump for another name of the same database', function () {
    autoDumping(function (MigrationRun $run): void {
        config(['database.connections.alias' => config("database.connections.{$run->default->connection}")]);
        $run->migration('000001_posts', creates('posts'));

        [, , $dumps] = $run->artisan('migrate', ['--database' => 'alias']);

        expect($dumps)->toBe(0);
    });
});

it('keeps what was migrated after a command inside it lost its end', function () {
    autoDumping(function (MigrationRun $run): void {
        foreach ([CommandStarting::class, CommandFinished::class, MigrationsStarted::class, MigrationEnded::class, MigrationsEnded::class] as $event) {
            Event::forget($event);
        }
        Event::listen(CommandFinished::class, fn (CommandFinished $event) => $event->command === 'migrate:status' ? false : null);
        app()->register(PhemaServiceProvider::class, force: true);
        $run->migration('000001_posts', creates('posts'));

        [, , $dumps] = command($run, function () use ($run): void {
            Artisan::call('migrate:status');
            app('migrator')->getRepository()->createRepository();
            app('migrator')->run([$run->directory.'/migrations']);
        });

        expect($dumps)->toBe(1)->and($run->file())->toContain("Schema::create('posts'");
    });
});

it('dumps for a migration run elsewhere that migrates the default connection inside it', function () {
    autoDumping(function (MigrationRun $run): void {
        $path = var_export($run->directory.'/inner', true);
        $default = var_export($run->default->connection, true);
        mkdir($run->directory.'/inner');
        file_put_contents($run->directory.'/inner/2024_01_02_000000_inner.php', "<?php return new class extends Illuminate\\Database\\Migrations\\Migration { public function up(): void { Illuminate\\Support\\Facades\\Schema::create('inner', fn (\$t) => \$t->increments('id')); } };");
        $run->migration('000001_outer', "Artisan::call('migrate', ['--database' => {$default}, '--path' => {$path}, '--realpath' => true]);");

        [, , $dumps] = $run->artisan('migrate', ['--database' => $run->other->connection]);

        expect($dumps)->toBe(1)->and($run->file())->toContain("Schema::create('inner'");
    });
});

it('keeps the old file when the migrator failed on another connection in the same command', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));

        [$exit, $output, $dumps] = command($run, function () use ($run): void {
            Artisan::call('migrate', migratingFrom($run, $run->default->connection));
            DB::connection($run->other->connection)->statement('create table posts (id integer)');

            try {
                app('migrator')->usingConnection($run->other->connection, function () use ($run): void {
                    app('migrator')->getRepository()->createRepository();
                    app('migrator')->run([$run->directory.'/migrations']);
                });
            } catch (QueryException) {
                // The command carries on.
            }
        });

        // Every run is counted, wherever it was: in doubt there is no dump.
        expect([$exit, $dumps])->toBe([0, 0])->and($output)->toContain('The schema file was not updated because a migration or its command failed; once the migration is fixed and has run, the file is updated. To write it now, run phema:dump.');
    });
});

it('does not dump after a command that migrated and then failed', function (string $how) {
    autoDumping(function (MigrationRun $run) use ($how): void {
        $run->migration('000001_posts', creates('posts'));

        if ($how === 'a seeder') {
            expect(fn () => $run->artisan('migrate', ['--seed' => true, '--seeder' => 'NoSuchSeeder']))->toThrow(Exception::class);
        } else {
            expect(fn () => command($run, function () use ($run): void {
                app('migrator')->getRepository()->createRepository();
                app('migrator')->run([$run->directory.'/migrations']);

                throw new RuntimeException('after migrating');
            }))->toThrow(RuntimeException::class);
        }

        expect($run->dumps)->toBe(0)->and($run->file())->toBeNull();
    });
})->with(['a seeder', 'a command of its own']);

it('does not dump after migrate --graceful swallowed a failure', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));
        $run->migration('000002_broken', "DB::statement('nonsense');");

        [$exit, , $dumps] = $run->artisan('migrate', ['--graceful' => true]);

        expect([$exit, $dumps])->toBe([0, 0])->and($run->file())->toBeNull();
    });
});

it('dumps once, at the end, when a seeder migrates during migrate', function () {
    autoDumping(function (MigrationRun $run): void {
        $path = $run->directory.'/inner';
        mkdir($path);
        file_put_contents($path.'/2024_01_02_000000_inner.php', "<?php return new class extends Illuminate\\Database\\Migrations\\Migration { public function up(): void { Illuminate\\Support\\Facades\\Schema::create('inner', fn (\$t) => \$t->increments('id')); } };");
        config(['phema.test_seeder_path' => $path]);
        $run->migration('000001_posts', creates('posts'));

        [$exit, $output, $dumps] = $run->artisan('migrate', ['--seed' => true, '--seeder' => CommandRunningSeeder::class]);

        // The migrate command around the inner one is the one that dumps.
        expect([$exit, $dumps])->toBe([0, 1])
            ->and(config('phema.test_dumped_during_seeding'))->toBeFalse()
            ->and($output)->toContain('Schema dumped')
            ->and($run->file())->toContain("Schema::create('inner'")->toContain("Schema::create('posts'");
    });
});

it('does not dump when a command swallows a failed migration of the default connection', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));

        [$exit, , $dumps] = command($run, function () use ($run): void {
            app('migrator')->getRepository()->createRepository();
            app('migrator')->run([$run->directory.'/migrations']);
            $run->migration('000002_broken', "DB::statement('nonsense');");

            try {
                app('migrator')->run([$run->directory.'/migrations']);
            } catch (QueryException) {
                // The command carries on.
            }
        });

        expect([$exit, $dumps])->toBe([0, 0]);
    });
});

it('keeps what a command told that lost its end, when the next one takes its place', function () {
    autoDumping(function (MigrationRun $run): void {
        foreach ([CommandStarting::class, CommandFinished::class, MigrationsStarted::class, MigrationEnded::class, MigrationsEnded::class] as $event) {
            Event::forget($event);
        }
        Event::listen(CommandFinished::class, fn (CommandFinished $event) => $event->command === 'migrate' ? false : null);
        app()->register(PhemaServiceProvider::class, force: true);
        $run->migration('000001_posts', creates('posts'));

        [, , $dumps] = command($run, function () use ($run): void {
            Artisan::call('migrate', migratingFrom($run, $run->default->connection));
            Artisan::call('migrate:status');
        });

        expect($dumps)->toBe(1)->and($run->file())->toContain("Schema::create('posts'");
    });
});

it('dumps the database the outermost command started with, not what an inner one found', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));

        // Migrating the central database from inside a tenant.
        [, , $dumps] = command($run, function () use ($run): void {
            DB::setDefaultConnection($run->other->connection);
            DB::statement('create table tenant_only (id integer)');
            Artisan::call('migrate', migratingFrom($run, $run->default->connection));
        });

        expect($dumps)->toBe(1)
            ->and($run->file())->toContain("Schema::create('posts'")
            ->and($run->file())->not->toContain('tenant_only');
    });
});

it('leaves commands alone in an application without a default connection', function () {
    autoDumping(function (MigrationRun $run): void {
        config(['database.default' => null]);
        Exceptions::fake();

        expect(Artisan::call('env'))->toBe(0);

        Exceptions::assertNothingReported();
    });
});

it('reports its own mistakes to the application instead of breaking the command', function () {
    autoDumping(function (MigrationRun $run): void {
        app()->instance('migrator', new class(app('migration.repository'), app('db'), app('files'), app('events')) extends Migrator
        {
            public function getConnection()
            {
                throw new RuntimeException('not to be had');
            }
        });
        Exceptions::fake();
        $run->migration('000001_posts', creates('posts'));

        [$exit] = $run->artisan('migrate');

        expect($exit)->toBe(0);
        Exceptions::assertReported(fn (RuntimeException $error): bool => $error->getMessage() === 'not to be had');
    });
});

it('is not put off by settings that do not choose the database', function () {
    autoDumping(function (MigrationRun $run): void {
        $name = $run->default->connection;
        $run->migration('000001_posts', creates('posts'));

        [, , $dumps] = command($run, function () use ($run, $name): void {
            config(["database.connections.{$name}.busy_timeout" => 5000]);
            DB::purge($name);
            Artisan::call('migrate', migratingFrom($run, $name));
        });

        expect($dumps)->toBe(1);
    });
});

it('keeps the old file after a failed run was caught, and says so', function (string $how) {
    autoDumping(function (MigrationRun $run) use ($how): void {
        $run->migration('000001_posts', creates('posts'), "Schema::drop('posts');");
        $run->artisan('migrate');
        $old = $run->file();

        [$exit, $output, $dumps] = command($run, function () use ($run, $how): void {
            $run->migration('000002_broken', "DB::statement('nonsense');");

            try {
                $how === 'Artisan::call()'
                    ? Artisan::call('migrate', migratingFrom($run, $run->default->connection))
                    : app('migrator')->run([$run->directory.'/migrations']);
            } catch (QueryException) {
                // The command carries on, and tries again without the bad one.
            }

            unlink($run->directory.'/migrations/2024_01_01_000002_broken.php');
            $run->migration('000003_comments', creates('comments'));
            Artisan::call('migrate', migratingFrom($run, $run->default->connection));
        });

        // In doubt there is no dump: an old file with a warning is right.
        expect([$exit, $dumps])->toBe([0, 0])
            ->and($output)->toContain('The schema file was not updated because a migration or its command failed; once the migration is fixed and has run, the file is updated. To write it now, run phema:dump.')
            ->and($run->file())->toBe($old);
    });
})->with(['Artisan::call()', 'the migrator']);

it('takes each setting that chooses the database as another database', function (string $key, mixed $value) {
    autoDumping(function (MigrationRun $run) use ($key, $value): void {
        $name = $run->default->connection;
        $run->migration('000001_posts', creates('posts'));

        [$exit, $output, $dumps] = command($run, function () use ($run, $name, $key, $value): void {
            app('migrator')->getRepository()->createRepository();
            app('migrator')->run([$run->directory.'/migrations']);
            config(["database.connections.{$name}.{$key}" => $value]);
        });

        expect([$exit, $dumps])->toBe([0, 0])
            ->and($output)->toContain("the connection [{$name}] points to another database now");
    });
})->with([
    ['url', 'sqlite:///elsewhere'], ['host', 'elsewhere'], ['port', 1], ['unix_socket', '/elsewhere'], ['database', '/elsewhere'],
    ['schema', 'elsewhere'], ['search_path', 'elsewhere'], ['prefix', 'x_'], ['driver', 'mysql'],
    ['read.host', 'elsewhere'], ['write.host', 'elsewhere'],
]);

it('says nothing about a changed connection when auto-dump has been turned off', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));

        [, $output] = command($run, function () use ($run): void {
            app('migrator')->getRepository()->createRepository();
            app('migrator')->run([$run->directory.'/migrations']);
            config(["database.connections.{$run->default->connection}.host" => 'elsewhere', 'phema.dumps_enabled' => false]);
        });

        expect($output)->not->toContain('schema file');
    });
});

it('says that the file is out of date when a command fails after changing the database', function (string $how) {
    autoDumping(function (MigrationRun $run) use ($how): void {
        $run->migration('000001_posts', creates('posts'), "Schema::drop('posts');");
        $run->artisan('migrate');
        $old = $run->file();
        $run->migration('000002_comments', creates('comments'), "Schema::drop('comments');");
        $output = new BufferedOutput;

        if ($how === 'a later migration') {
            $run->migration('000003_broken', "DB::statement('nonsense');");
        }

        try {
            Artisan::call('migrate', migratingFrom($run, $run->default->connection)
                + ($how === 'its seeder' ? ['--seed' => true, '--seeder' => 'NoSuchSeeder'] : [])
                + ($how === 'graceful' ? ['--graceful' => true] : []), $output);
        } catch (Exception) {
            // The failure itself is not the point.
        }

        // After a seeder every migration finished, so dumping now is safe.
        $advice = $how === 'its seeder' ? 'run phema:dump.' : 'once the migration is fixed and has run, the file is updated. To write it now, run phema:dump.';

        expect($output->fetch())->toContain("The schema file was not updated because a migration or its command failed; {$advice}")
            ->and($run->file())->toBe($old);
    });
})->with(['a later migration', 'its seeder']);

it('says that the file is out of date when migrate --graceful gives up half way', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));
        $run->migration('000002_broken', "DB::statement('nonsense');");

        [$exit, $output, $dumps] = $run->artisan('migrate', ['--graceful' => true]);

        expect([$exit, $dumps])->toBe([0, 0])->and($output)->toContain('The schema file was not updated');
    });
});

it('says nothing when a command fails before any migration began', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));
        $output = null;

        try {
            [, $output] = command($run, function (): void {
                throw new RuntimeException('before any migration');
            });
        } catch (RuntimeException) {
            // The failure itself is not the point.
        }

        expect($output)->toBeNull()->and(Artisan::output())->not->toContain('schema file');
    });
});

it('lets no listener break a command when the config throws', function (bool $fromTheStart) {
    autoDumping(function (MigrationRun $run) use ($fromTheStart): void {
        $run->migration('000001_posts', creates('posts'));
        $config = new BreakableConfig(app('config')->all());
        app()->instance('config', $config);
        Exceptions::fake();
        $connect = fn () => DB::connection($run->default->connection)->getPdo();
        $connect();
        $config->broken = $fromTheStart;

        [$exit] = command($run, function () use ($run, $config): void {
            $config->broken = true;
            app('migrator')->getRepository()->createRepository();
            app('migrator')->run([$run->directory.'/migrations']);
            event(new DatabaseRefreshed($run->default->connection));
            event(new SchemaLoaded(DB::connection($run->default->connection), 'schema.sql'));
        });

        // Testbench reads the config while tearing down.
        $config->broken = false;

        expect($exit)->toBe(0)->and($run->file())->toBeNull();
        Exceptions::assertReported(fn (RuntimeException $error): bool => $error->getMessage() === 'broken config');
    });
})->with([true, false]);

it('dumps once at the end of a command that migrates itself and through others', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));

        [, , $dumps] = command($run, function () use ($run): void {
            app('migrator')->getRepository()->createRepository();
            app('migrator')->run([$run->directory.'/migrations']);
            $run->migration('000002_comments', creates('comments'));
            Artisan::call('migrate', migratingFrom($run, $run->default->connection));
        });

        expect($dumps)->toBe(1)->and($run->file())->toContain("Schema::create('comments'");
    });
});

it('listens when a provider of the application turns auto-dump on', function (string $phase, bool $on) {
    $app = new Application(sys_get_temp_dir());
    $app->registerCoreContainerAliases();
    $app->instance('config', new Repository(['phema' => ['auto_dump_on_migration' => false, 'dumps_enabled' => true]]));
    $app->register(PhemaServiceProvider::class);
    // Registered after ours, as an application's providers are.
    $app->register(new class($app, $phase, $on) extends ServiceProvider
    {
        public function __construct(Application $app, private readonly string $phase, private readonly bool $on)
        {
            parent::__construct($app);
        }

        public function register(): void
        {
            if ($this->phase === 'register') {
                config()->set('phema.auto_dump_on_migration', $this->on);
            }
        }

        public function boot(): void
        {
            if ($this->phase === 'boot') {
                config()->set('phema.auto_dump_on_migration', $this->on);
            }
        }
    });

    try {
        $app->boot();

        expect($app->make('events')->hasListeners(MigrationsEnded::class))->toBe($on);
    } finally {
        Container::setInstance(app());
        Facade::setFacadeApplication(app());
        Facade::clearResolvedInstances();
    }
})->with(['register', 'boot'])->with([true, false]);

it('does not dump a half applied schema when a run inside a failing one succeeded', function (bool $graceful) {
    autoDumping(function (MigrationRun $run) use ($graceful): void {
        $path = var_export($run->directory.'/inner', true);
        mkdir($run->directory.'/inner');
        file_put_contents($run->directory.'/inner/2024_01_02_000000_inner.php', '<?php return new class extends Illuminate\\Database\\Migrations\\Migration { public function up(): void {} };');
        $run->migration('000001_posts', creates('posts'));
        $run->migration('000002_broken', "app('migrator')->run([{$path}]); DB::statement('nonsense');");

        try {
            [, $output] = $run->artisan('migrate', ['--graceful' => $graceful]);
            expect($output)->toContain('The schema file was not updated');
        } catch (QueryException) {
            // Without --graceful the failure reaches the caller.
        }

        expect($run->dumps)->toBe(0)->and($run->file())->toBeNull();
    });
})->with([false, true]);

it('does not dump the empty database after a command caught a migrate:refresh that failed after its reset', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'), "Schema::drop('posts');");
        $run->artisan('migrate');
        $old = $run->file();

        [$exit, $output, $dumps] = command($run, function () use ($run): void {
            Event::listen(MigrationsEnded::class, function (MigrationsEnded $event): void {
                if ($event->method === 'down') {
                    throw new RuntimeException('between the halves');
                }
            });

            try {
                Artisan::call('migrate:refresh', migratingFrom($run, $run->default->connection));
            } catch (RuntimeException) {
                // The command carries on, and succeeds.
            }
        });

        expect([$exit, $dumps])->toBe([0, 0])
            ->and($output)->toContain('The schema file was not updated because a migration or its command failed; once the migration is fixed and has run, the file is updated. To write it now, run phema:dump.')
            ->and($run->file())->toBe($old);
    });
});

it('resolves nothing of a dump for a command that does not migrate', function () {
    autoDumping(function (MigrationRun $run): void {
        Artisan::call('env');

        expect(app()->resolved(Dumper::class))->toBeFalse();
    });
});

it('keeps counting a run whose connection changed its database while it ran', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));
        $name = $run->default->connection;
        $key = "database.connections.{$name}.database";

        [, $output, $dumps] = command($run, function () use ($run, $key): void {
            $migrator = app('migrator');
            $migrator->getRepository()->createRepository();
            $migrator->run([$run->directory.'/migrations']);
            $run->migration('000002_broken', "DB::statement('nonsense');");

            try {
                $migrator->run([$run->directory.'/migrations']);
            } catch (QueryException) {
                // The command carries on.
            }

            // Starts while the name stands for another database, and puts it back.
            unlink($run->directory.'/migrations/2024_01_01_000002_broken.php');
            $original = var_export(config($key), true);
            $run->migration('000003_restores', 'config(['.var_export($key, true)." => {$original}]);");
            config([$key => '/elsewhere']);
            $migrator->run([$run->directory.'/migrations']);
        });

        expect($dumps)->toBe(0)->and($output)->toContain('The schema file was not updated because a migration or its command failed; once the migration is fixed and has run, the file is updated. To write it now, run phema:dump.');
    });
});

it('does not dump the empty database after a command of the application failed half way through a refresh', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'), "Schema::drop('posts');");
        $run->artisan('migrate');
        $old = $run->file();
        app(Kernel::class)->registerCommand(new RebuildCommand);

        [$exit, $output, $dumps] = command($run, function () use ($run): void {
            Event::listen(MigrationsEnded::class, function (MigrationsEnded $event): void {
                if ($event->method === 'down') {
                    throw new RuntimeException('between the halves');
                }
            });

            try {
                Artisan::call('app:rebuild', migratingFrom($run, $run->default->connection));
            } catch (RuntimeException) {
                // The command carries on, and succeeds.
            }
        });

        expect([$exit, $dumps])->toBe([0, 0])
            ->and($output)->toContain('The schema file was not updated because a migration or its command failed; once the migration is fixed and has run, the file is updated. To write it now, run phema:dump.')
            ->and($run->file())->toBe($old);
    });
});

it('dumps after a good migrate that follows a failed one in the same process', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_broken', "DB::statement('nonsense');");

        expect(fn () => $run->artisan('migrate'))->toThrow(QueryException::class);

        unlink($run->directory.'/migrations/2024_01_01_000001_broken.php');
        $run->migration('000002_posts', creates('posts'));
        [, , $dumps] = $run->artisan('migrate');

        expect($dumps)->toBe(1)->and($run->file())->toContain("Schema::create('posts'");
    });
});

it('lets no command break when reporting a mistake fails too', function () {
    autoDumping(function (MigrationRun $run): void {
        app()->instance('migrator', new class(app('migration.repository'), app('db'), app('files'), app('events')) extends Migrator
        {
            public function getConnection()
            {
                throw new RuntimeException('not to be had');
            }
        });
        $handler = new FailingExceptionHandler;
        app()->instance(ExceptionHandler::class, $handler);
        $run->migration('000001_posts', creates('posts'));

        [$exit] = $run->artisan('migrate');

        expect($exit)->toBe(0)->and($handler->reported)->toBeGreaterThan(0);
    });
});

it('dumps although a command inside failed before anything was migrated', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));

        [$exit, , $dumps] = command($run, function () use ($run): void {
            expect(fn () => Artisan::call('migrate', ['--database' => 'nowhere']))->toThrow(InvalidArgumentException::class);

            Artisan::call('migrate', migratingFrom($run, $run->default->connection));
        });

        expect([$exit, $dumps])->toBe([0, 1])->and($run->file())->toContain("Schema::create('posts'");
    });
});

/** Creates a table and then fails, in a transaction or not: only without one is the table left. */
function breaks(MigrationRun $run, string $name, bool $withinTransaction = true): void
{
    $flag = $withinTransaction ? 'true' : 'false';
    file_put_contents("{$run->directory}/migrations/2024_01_01_{$name}.php", <<<PHP
        <?php

        return new class extends Illuminate\\Database\\Migrations\\Migration
        {
            public \$withinTransaction = {$flag};

            public function up(): void
            {
                Illuminate\\Support\\Facades\\Schema::create('half', fn (\$t) => \$t->increments('id'));
                Illuminate\\Support\\Facades\\DB::statement('nonsense');
            }
        };
        PHP);
}

it('warns too when a command catches the failure and succeeds', function () {
    autoDumping(function (MigrationRun $run): void {
        breaks($run, '000001_half', false);

        [$exit, $output, $dumps] = command($run, function () use ($run): void {
            try {
                Artisan::call('migrate', migratingFrom($run, $run->default->connection));
            } catch (QueryException) {
                // The command carries on, and succeeds.
            }
        });

        expect([$exit, $dumps])->toBe([0, 0])
            ->and($output)->toContain('The schema file may be out of date')
            ->and($run->file())->toBeNull();
    });
});

it('says nothing about the default database when only another one failed to migrate', function () {
    autoDumping(function (MigrationRun $run): void {
        breaks($run, '000001_half', false);
        $output = new BufferedOutput;

        expect(fn () => Artisan::call('migrate', migratingFrom($run, $run->other->connection), $output))
            ->toThrow(QueryException::class)
            ->and($output->fetch())->not->toContain('schema file');
    });
});

it('counts no migration as begun when it only pretended', function () {
    autoDumping(function (MigrationRun $run): void {
        $run->migration('000001_posts', creates('posts'));
        app('migrator')->getRepository()->setSource($run->default->connection);
        app('migrator')->getRepository()->createRepository();

        [, $output] = $run->artisan('migrate', ['--pretend' => true]);
        expect($output)->not->toContain('schema file');

        // Even where the command fails afterwards.
        expect(fn () => command($run, function () use ($run): void {
            app('migrator')->run([$run->directory.'/migrations'], ['pretend' => true]);

            throw new RuntimeException('after pretending');
        }))->toThrow(RuntimeException::class)
            ->and(Artisan::output())->not->toContain('schema file');
    });
});

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql');

foreach ($plan->run as $engine) {
    it("warns that the file may be out of date when the only migration failed on {$engine}", function () use ($engine) {
        $database = TestDatabase::fresh($engine, 'a');

        try {
            autoDumping(function (MigrationRun $run) use ($engine, $database): void {
                config(['database.default' => $database->connection]);
                breaks($run, '000001_half');
                $output = new BufferedOutput;

                // The command ends with exit code 1.
                expect(fn () => Artisan::call('migrate', migratingFrom($run, $database->connection), $output))
                    ->toThrow(QueryException::class);

                expect($output->fetch())->toContain('The schema file may be out of date because a migration or its command failed; once the migration is fixed and has run, the file is updated. To write it now, run phema:dump.')
                    ->and($run->file())->toBeNull()
                    // PostgreSQL rolls the migration back, and Phema cannot tell; the others leave the table.
                    ->and(Schema::connection($database->connection)->hasTable('half'))->toBe($engine !== 'pgsql');
            });
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach ($plan->skip as $engine => $reason) {
    it("warns when the only migration failed on {$engine}")->skip($reason);
}

it('forgets what an earlier command in the same process began', function () {
    autoDumping(function (MigrationRun $run): void {
        breaks($run, '000001_half', false);

        expect(fn () => $run->artisan('migrate'))->toThrow(QueryException::class);

        expect(fn () => command($run, function (): void {
            throw new RuntimeException('before any migration');
        }))->toThrow(RuntimeException::class)
            ->and(Artisan::output())->not->toContain('schema file');
    });
});

it('takes no decision to dump from a migration having begun', function () {
    autoDumping(function (MigrationRun $run): void {
        // Ends on settings that name another database, so it does not count as a change.
        $key = "database.connections.{$run->default->connection}.host";
        $run->migration('000001_moves', 'config(['.var_export($key, true)." => 'elsewhere']);");

        [$exit, $output, $dumps] = $run->artisan('migrate');

        expect([$exit, $dumps])->toBe([0, 0])->and($output)->not->toContain('schema file');
    });
});

it('remembers a begun migration after a later one succeeded elsewhere', function () {
    autoDumping(function (MigrationRun $run): void {
        breaks($run, '000001_half', false);

        [$exit, $output, $dumps] = command($run, function () use ($run): void {
            try {
                Artisan::call('migrate', migratingFrom($run, $run->default->connection));
            } catch (QueryException) {
                // The command carries on.
            }

            unlink($run->directory.'/migrations/2024_01_01_000001_half.php');
            $run->migration('000002_posts', creates('posts'));
            Artisan::call('migrate', migratingFrom($run, $run->other->connection));
        });

        expect([$exit, $dumps])->toBe([0, 0])
            ->and($output)->toContain('The schema file may be out of date');
    });
});
