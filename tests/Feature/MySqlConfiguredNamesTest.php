<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Dump\Dumper;
use Phema\ServerNames;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\MySql;
use Phema\Tests\Support\Printed;

/*
 * A server with lower_case_table_names set ignores case in table names, so the
 * capitals of a configured name need not be those it reports. Elsewhere "Users"
 * and "users" are two tables, and stay so.
 */

/**
 * @param  array<string, mixed>  $config
 * @return array{string, string} The schema file and what phema:dump said.
 */
function configuredDump(MySqlConnection $connection, array $config = []): array
{
    $path = sys_get_temp_dir().'/'.Engines::databaseName('a').'.names.php';
    config(['phema.schema_file' => $path, 'phema.dumps_enabled' => true] + $config);

    try {
        expect(Artisan::call('phema:dump', ['--database' => $connection->getName()]))->toBe(0);
        $said = Artisan::output();

        return [(string) file_get_contents($path), $said];
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
}

/**
 * @param  array<string, mixed>  $config
 * @param  array<string, mixed>  $loading  What changes once the file is written.
 */
function configuredLoad(MySqlConnection $from, MySqlConnection $to, array $config = [], string $command = 'phema:load', array $loading = []): string
{
    $path = sys_get_temp_dir().'/'.Engines::databaseName('a').'.names.php';
    config(['phema.schema_file' => $path, 'phema.dumps_enabled' => true] + $config);

    try {
        expect(Artisan::call('phema:dump', ['--database' => $from->getName()]))->toBe(0);
        config($loading);
        $code = Artisan::call($command, ['--database' => $to->getName(), '--force' => true]);
        $said = Artisan::output();
        expect([$code, $code === 0 ? '' : $said])->toBe([0, '']);

        return $said;
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
}

/**
 * Puts a server with this lower_case_table_names behind the same Connection
 * object, as after a failover: the real one, but for what it says of the setting.
 */
function behindServer(MySqlConnection $connection, string $setting): void
{
    $config = array_map(fn (mixed $value): string => is_scalar($value) ? (string) $value : '', (array) $connection->getConfig());
    $dsn = "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']};charset=utf8mb4";
    $pdo = new class($dsn, $config['username'], $config['password']) extends PDO
    {
        public string $setting = '0';

        /** @param  array<array-key, mixed>  $options */
        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            return parent::prepare(str_replace('@@lower_case_table_names', $this->setting, $query), $options);
        }
    };
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setting = $setting;
    $connection->setPdo($pdo)->setReadPdo(null);
}

function folds(MySqlConnection $connection): bool
{
    return ! in_array($connection->scalar('select @@lower_case_table_names'), [0, '0'], true);
}

/** A migrations table with one name in it, as Laravel's migrate leaves it. */
function configuredMigrations(MySqlConnection $connection, string $table): void
{
    $connection->statement("create table {$table} (id int auto_increment primary key, migration varchar(255) not null, batch int not null)");
    $connection->statement("insert into {$table} (migration, batch) values ('2024_01_01_000000_users', 1)");
}

foreach (MySql::variants() as $variant) {
    test("{$variant}: a prefix with capitals finds its tables", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $a = MySql::onPrefix($a, 'Pre_');
            $b = MySql::onPrefix($b, 'Pre_');
            Schema::connection($a->getName())->create('parents', fn (Blueprint $table) => $table->id());
            Schema::connection($a->getName())->create('children', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('parent_id')->constrained('parents');
                $table->timestamp('seen_at')->nullable();
            });
            configuredMigrations($a, 'Pre_migrations');

            [$file, $said] = configuredDump($a);

            expect($file)->toContain("Schema::create('parents'", "Schema::create('children'", "->foreign(['parent_id']", "'seen_at'", '2024_01_01_000000_users');
            expect(str_contains($file, "Schema::create('migrations'"))->toBeFalse()
                ->and(str_contains($said, 'prefix'))->toBeFalse();

            $said = configuredLoad($a, $b);

            expect($said)->toContain('2 tables created');
            expect(str_contains($said, 'untouched'))->toBeFalse()
                ->and(Schema::connection($b->getName())->hasTable('children'))->toBeTrue();
        });
    });

    test("{$variant}: the migrations table is not written, however it is spelt", function (string $configured) use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) use ($configured) {
            $a->statement('create table users (id int primary key)');
            configuredMigrations($a, 'Schema_Log');
            $config = ['database.migrations' => ['table' => str_replace('{database}', $a->getDatabaseName(), $configured)]];

            [$file] = configuredDump($a, $config);

            expect($file)->toContain("Schema::create('users'", '2024_01_01_000000_users');
            expect(stripos($file, 'schema_log'))->toBeFalse();

            // The load writes the name into the table of the connection it goes to.
            $config = ['database.migrations' => ['table' => 'Schema_Log']];
            expect(configuredLoad($a, $b, $config))->toContain('1 table created and 1 migration recorded')
                ->and($b->table('Schema_Log')->count())->toBe(1);
        });
    })->with(['alone' => 'Schema_Log', 'with its database' => '{database}.Schema_Log']);

    test("{$variant}: a table with other capitals than the pattern is left out only where the server folds", function (string $pattern, string $gone) use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) use ($pattern, $gone) {
            $a->statement('create table Users (id int primary key, Secret int)');
            $folded = folds($a);

            [$file, $said] = configuredDump($a, ['phema.ignore' => [$pattern]]);

            // Elsewhere "users" is not the table "Users".
            expect(str_contains($file, $gone))->toBe(! $folded)
                ->and(str_contains($said, 'Left out by "ignore"'))->toBe($folded);
        });
    })->with([
        'a table' => ['table:USERS', "Schema::create('"],
        'a column' => ['column:USERS.secret', 'ecret'],
        'a wildcard' => ['table:US*', "Schema::create('"],
    ]);

    test("{$variant}: a prefix with capitals keeps hash indexes and the actions keys need", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $a = MySql::onPrefix($a, 'Pre_');
            $b = MySql::onPrefix($b, 'Pre_');
            $maria = $a->isMaria();
            // MariaDB adds this key only with "no action" and keeps a hash index; both are looked up by table.
            $a->statement('create table Pre_parents (id int primary key, code int null, unique by_code (code))');
            $a->statement('create table Pre_children (id int primary key, code int not null, other int, added timestamp(3) not null default current_timestamp(3), '
                .'key by_code (code), unique by_other (other)'.($maria ? ' using hash' : '').', '
                .'constraint child_parent foreign key (code) references Pre_parents (code) on delete no action on update cascade)');

            [$file] = configuredDump($a);

            expect($file)->toContain("->onDelete('no action')");
            expect(str_contains($file, "'hash'"))->toBe($maria);

            configuredLoad($a, $b);
            $definition = MySql::snapshotOfTable($b, $b->getTablePrefix().'children');

            expect(str_contains($definition, 'USING HASH'))->toBe($maria);
        });
    });

    test("{$variant}: what cannot be dumped is found under a prefix with capitals", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a = MySql::onPrefix($a, 'Pre_');
            $a->unprepared('create table Pre_events (id int primary key) stats_persistent=1');
            $a->unprepared('create trigger touch before insert on Pre_events for each row set new.id = new.id');

            expect(Printed::problems(MySql::translate($a)))->toContain('trigger:events.touch', 'option:events.stats_persistent');
        });
    });

    test("{$variant}: a table with a prefix in other capitals is not reported as left untouched", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $a = MySql::onPrefix($a, 'Pre_');
            $b = MySql::onPrefix($b, 'Pre_');
            $a->statement('create table Pre_users (id int primary key)');
            // Has the prefix on every server: as spelt, or folded.
            $b->statement('create table Pre_older (id int primary key)');

            $said = configuredLoad($a, $b);

            expect($said)->toContain('1 table created');
            expect(str_contains($said, 'untouched'))->toBeFalse();
        });
    });

    test("{$variant}: setup:fresh knows its database by a name in other capitals", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            // Letters outside ASCII, which strcasecmp() does not fold.
            $name = $b->getDatabaseName().'_Ü';
            $b->statement("create database `{$name}`");

            try {
                config(['database.connections.umlaut' => [...(array) $b->getConfig(), 'name' => 'umlaut', 'database' => $name]]);
                $connection = MySql::connection('umlaut');
                $connection->statement('create table old (id int primary key)');
                $a->statement('create table users (id int primary key)');

                configuredLoad($a, $connection, [], 'phema:setup:fresh');

                $tables = array_column(Schema::connection('umlaut')->getTables(), 'name');

                expect($tables)->toContain('users')
                    ->and(in_array('old', $tables, true))->toBeFalse();
            } finally {
                DB::purge('umlaut');
                $b->statement("drop database `{$name}`");
            }
        });
    });

    test("{$variant}: a migrations table named with its database in other capitals is not counted as a table", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $a->statement('create table users (id int primary key)');
            configuredMigrations($a, 'Schema_Log');
            // Where the server does not fold, only its own spelling names the database.
            $database = folds($b) ? strtoupper($b->getDatabaseName()) : $b->getDatabaseName();

            $said = configuredLoad($a, $b, ['database.migrations' => ['table' => 'Schema_Log']], 'phema:load', [
                'database.migrations' => ['table' => "{$database}.Schema_Log"],
            ]);

            expect($said)->toContain('1 table created and 1 migration recorded');
        });
    });

    test("{$variant}: each dump asks the server it reads how it compares names", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->statement('create table users (id int primary key)');
            $path = sys_get_temp_dir().'/'.Engines::databaseName('a').'.names.php';
            config(['phema.schema_file' => $path, 'phema.ignore' => ['table:Users']]);

            try {
                foreach (['1' => false, '0' => true] as $setting => $written) {
                    behindServer($a, (string) $setting);
                    app(Dumper::class)->dump($a);

                    expect(str_contains((string) file_get_contents($path), "Schema::create('users'"))->toBe($written);
                }
            } finally {
                is_file($path) && unlink($path);
            }
        });
    });

    test("{$variant}: a pretended query says nothing about the server", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            behindServer($a, '1');
            $names = new ServerNames($a);

            $a->pretend(fn () => expect($names->folds())->toBeFalse());

            expect($names->folds())->toBeTrue();

            behindServer($a, "'what'");

            expect(fn () => (new ServerNames($a))->folds())->toThrow(LogicException::class);
        });
    });

    test("{$variant}: the queries do not grow with the names outside ASCII", function (string $setting, int $lowering) use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) use ($setting, $lowering) {
            $a = MySql::onPrefix($a, 'pre_');
            behindServer($a, $setting);
            $path = sys_get_temp_dir().'/'.Engines::databaseName('a').'.names.php';
            config(['phema.schema_file' => $path, 'phema.ignore' => ['table:other']]);
            $sent = [];
            $a->listen(function (QueryExecuted $query) use (&$sent): void {
                $sent[] = $query->sql;
            });
            $asked = function (string $needle) use (&$sent): int {
                return count(array_filter($sent, fn (string $sql): bool => str_contains($sql, $needle)));
            };

            try {
                foreach (range(1, 8) as $i) {
                    $a->statement("create table `pre_ä_{$i}` (`é` int primary key)");
                }

                $sent = [];
                app(Dumper::class)->dump($a);

                expect((string) file_get_contents($path))->toContain("Schema::create('ä_8'");
                expect($asked('lower_case_table_names'))->toBe(1)
                    ->and($asked('utf8mb3_general_ci'))->toBe($lowering);
            } finally {
                is_file($path) && unlink($path);
            }
        });
    })->with(['ignoring case' => ['1', 1], 'minding case' => ['0', 0]]);
}

foreach (Engines::only('mysql', 'mariadb')->skip as $engine => $reason) {
    test("{$engine}: configured names with capitals")->skip($reason);
}
