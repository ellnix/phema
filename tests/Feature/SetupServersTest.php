<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SetupApp;
use Phema\Tests\Support\TestDatabase;

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');

/**
 * Puts the settings on the database's connection.
 *
 * @param  array<string, mixed>  $settings
 */
function reconfigure(TestDatabase $database, array $settings): void
{
    foreach ($settings as $key => $value) {
        config(["database.connections.{$database->connection}.{$key}" => $value]);
    }

    foreach (['', '::read', '::write'] as $suffix) {
        DB::purge($database->connection.$suffix);
    }
}

/**
 * What tells two databases of an engine apart in a connection's settings.
 *
 * @return array{database: string}
 */
function place(TestDatabase $database): array
{
    return ['database' => $database->engine === 'sqlite' ? Engines::sqliteDatabasePath($database->name) : $database->name];
}

foreach ($plan->run as $engine) {
    test("{$engine}: the setup commands refuse a connection that can reach several servers", function (string $form, string $suffix) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($form, $suffix): void {
            $first = $app->database('a');
            $second = $app->database('b');
            SetupApp::precious($first);
            SetupApp::precious($second);
            $plain = (array) config("database.connections.{$first->connection}");
            // Two names of this machine: the refusal must come before either is tried.
            $hosts = ['127.0.0.1', 'localhost'];
            $list = [place($first), place($second)];
            reconfigure($first, match ($form) {
                'write list' => ['read' => place($first), 'write' => $list],
                'read list' => ['read' => $list, 'write' => []],
                'hosts' => ['host' => $hosts],
                'hosts under write' => ['read' => [], 'write' => ['host' => $hosts]],
                default => ['read' => ['host' => $hosts], 'write' => []],
            });
            SetupApp::production();

            foreach (['phema:setup', 'phema:setup:fresh'] as $command) {
                // Not forced: a question would fail the test.
                $exit = Artisan::call($command, ['--database' => $first->connection.$suffix, '--quiet' => true]);
                $output = Artisan::output();

                expect($exit)->toBe(1)
                    ->and($output)->toContain('can reach more than one server')
                    ->and(str_contains($output, 'This will drop'))->toBeFalse();
            }

            config(["database.connections.{$first->connection}" => $plain]);
            reconfigure($first, []);

            foreach ([$first, $second] as $database) {
                expect(SetupApp::table($database, 'precious')->value('value'))->toBe('keep')
                    ->and(SetupApp::schema($database)->hasTable('load_parents'))->toBeFalse();
            }
        });
    })->with([
        'a write list, plain name' => ['write list', ''],
        'a write list, ::write' => ['write list', '::write'],
        'a read list, ::read' => ['read list', '::read'],
        'several hosts' => ['hosts', ''],
        'several write hosts' => ['hosts under write', ''],
        'several read hosts, ::read' => ['hosts under read', '::read'],
    ]);

    test("{$engine}: the setup commands work with several read servers and one write server", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            reconfigure($database, ['read' => [place($database), place($database)], 'write' => [place($database)]]);

            expect(Artisan::call('phema:setup', ['--database' => $database->connection]))->toBe(0)
                ->and(Artisan::call('phema:setup:fresh', ['--database' => $database->connection]))->toBe(0)
                ->and(SetupApp::schema($database)->hasTable('later'))->toBeTrue();
        });
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('the setup commands refuse several direct hosts, which a plain name reaches too', function (string $suffix) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($suffix): void {
            $database = $app->database();
            SetupApp::precious($database);
            reconfigure($database, ['direct' => ['host' => ['127.0.0.1', 'localhost']]]);

            foreach (['phema:setup', 'phema:setup:fresh'] as $command) {
                $exit = Artisan::call($command, ['--database' => $database->connection.$suffix]);
                $output = Artisan::output();

                expect($exit)->toBe(1)->and($output)->toContain('through "direct"');
            }

            reconfigure($database, ['direct' => null]);
            expect(SetupApp::table($database, 'precious')->value('value'))->toBe('keep');
        });
    })->with(['plain name' => '', '::direct' => '::direct']);
}

foreach ($plan->run as $engine) {
    test("{$engine}: the setup commands refuse a ::read that is configured unlike the write server", function (string $command) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($command): void {
            $write = $app->database('a');
            $read = $app->database('b');
            reconfigure($write, ['read' => place($read), 'write' => []]);

            $exit = Artisan::call($command, ['--database' => $write->connection.'::read']);
            $output = Artisan::output();
            reconfigure($write, ['read' => null, 'write' => null]);

            expect($exit)->toBe(1)
                ->and($output)->toContain('may run on the write server')->toContain('without "::read"');

            foreach ([$write, $read] as $database) {
                expect(SetupApp::schema($database)->hasTable('load_parents'))->toBeFalse()
                    ->and(SetupApp::schema($database)->hasTable('migrations'))->toBeFalse();
            }
        });
    })->with(['phema:setup', 'phema:setup:fresh']);

    test("{$engine}: the setup commands take ::read where it is configured like the write server", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            reconfigure($database, ['read' => place($database), 'write' => []]);
            $name = $database->connection.'::read';

            expect(Artisan::call('phema:setup', ['--database' => $name]))->toBe(0)
                ->and(Artisan::call('phema:setup:fresh', ['--database' => $name]))->toBe(0)
                ->and(SetupApp::schema($database)->hasTable('later'))->toBeTrue();
        });
    });
}

foreach ($plan->run as $engine) {
    test("{$engine}: a read server that lags behind does not stop the setup commands", function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($engine): void {
            $database = $app->database('a');
            $lagging = $app->database('b');
            reconfigure($database, ['read' => place($lagging), 'write' => place($database)]);

            foreach (['phema:setup', 'phema:setup:fresh'] as $command) {
                $exit = Artisan::call($command, ['--database' => $database->connection]);
                $output = Artisan::output();

                expect($exit)->toBe(0)->and($output)->toContain('2 migrations recorded');
            }

            reconfigure($database, ['read' => null, 'write' => null]);
            expect(SetupApp::schema($database)->hasTable('later'))->toBeTrue()
                ->and(SetupApp::schema($lagging)->getTables($engine === 'sqlite' ? 'main' : ($engine === 'pgsql' ? 'public' : $lagging->name)))->toBe([]);
        });
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    test('the journal mode is that of the SQLite file written to, not of the one read', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database('a');
            $replica = $app->database('b');
            DB::connection($database->connection)->statement('pragma journal_mode = wal');
            reconfigure($database, ['read' => place($replica), 'write' => place($database)]);

            expect(Artisan::call('phema:setup:fresh', ['--database' => $database->connection]))->toBe(0);

            reconfigure($database, ['read' => null, 'write' => null]);
            expect(DB::connection($database->connection)->scalar('pragma journal_mode'))->toBe('wal')
                ->and(DB::connection($replica->connection)->scalar('pragma journal_mode'))->not->toBe('wal');
        });
    });
}

foreach (Engines::only('pgsql')->run as $engine) {
    test('the setup commands see several direct hosts when the driver comes from the url', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            $database = $app->database();
            $server = Engines::connectionConfig($database->engine, $database->name);
            assert(is_string($server['username']) && is_string($server['password']) && is_int($server['port']));
            // No driver among the settings: only the url names it.
            reconfigure($database, [
                'driver' => null,
                'url' => "pgsql://{$server['username']}:{$server['password']}@127.0.0.1:{$server['port']}/{$database->name}",
                'direct' => ['host' => ['127.0.0.1', 'localhost']],
            ]);

            $exit = Artisan::call('phema:setup', ['--database' => $database->connection]);
            $output = Artisan::output();

            expect($exit)->toBe(1)->and($output)->toContain('through "direct"');
        });
    });
}

foreach ($plan->skip as $engine => $reason) {
    test("{$engine}: setup and several servers")->skip($reason);
}
