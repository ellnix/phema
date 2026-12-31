<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Phema\Dump\SchemaFile;
use Phema\Load\Loader;
use Phema\Tests\Support\CarelessLaravel;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SetupApp;

foreach (Engines::only('sqlite')->run as $engine) {
    afterEach(function (): void {
        (new ReflectionProperty(Connection::class, 'resolvers'))->setValue(null, []);
    });

    test('a failure leaves no connection pretending, logging or switched', function (string $method) use ($engine) {
        SetupApp::run($engine, function (SetupApp $app) use ($method): void {
            CarelessLaravel::install();
            $database = $app->database();
            $default = DB::getDefaultConnection();
            config(['phema.schema_file' => $app->file('failing.php', '<?php return new class extends Phema\PhemaSchema { public function definition(): void { throw new LogicException("no"); } public function migrations(): array { return []; } };')]);
            $connection = DB::connection($database->connection);

            expect(fn () => app(Loader::class)->{$method}($connection, app(SchemaFile::class)->load()))->toThrow(Exception::class, 'no');

            $connection->statement('create table sent (id integer)');

            expect($connection->pretending())->toBeFalse()
                ->and($connection->logging())->toBeFalse()
                ->and(SetupApp::schema($database)->hasTable('sent'))->toBeTrue()
                ->and(DB::getDefaultConnection())->toBe($default);
        });
    })->with(['dryRun', 'load']);

    test('a database that cannot be asked leaves the default connection as it was', function () use ($engine) {
        SetupApp::run($engine, function (SetupApp $app): void {
            CarelessLaravel::install();
            $database = $app->database();
            $default = DB::getDefaultConnection();
            $app->file('broken.sqlite', str_repeat('not a database ', 100));
            config(["database.connections.{$database->connection}.database" => dirname($app->file('x', '')).'/broken.sqlite']);
            DB::purge($database->connection);

            expect(Artisan::call('phema:setup', ['--database' => $database->connection]))->toBe(1)
                ->and(DB::getDefaultConnection())->toBe($default);
        });
    });
}

test('the schema file that runs is the one on disk, whatever opcache keeps', function () {
    $directory = sys_get_temp_dir().'/'.Engines::databaseName().'_opcache';
    @mkdir("{$directory}/cache", recursive: true);
    $root = dirname(__DIR__, 2);
    file_put_contents("{$directory}/load.php", <<<PHP
        <?php
        require '{$root}/vendor/autoload.php';
        \$config = new Illuminate\Config\Repository(['phema' => ['schema_file' => '{$directory}/schema.php']]);
        \$file = new Phema\Dump\SchemaFile(new Illuminate\Filesystem\Filesystem, \$config, new Illuminate\Foundation\Application);
        echo implode(\$file->load()->migrations());
        PHP);

    try {
        $seen = [];

        foreach (['old', 'new'] as $name) {
            file_put_contents("{$directory}/schema.php", "<?php return new class extends Phema\PhemaSchema { public function definition(): void {} public function migrations(): array { return ['{$name}']; } };");
            $seen[] = shell_exec(implode(' ', array_map(escapeshellarg(...), [
                PHP_BINARY, '-d', 'opcache.enable_cli=1', '-d', "opcache.file_cache={$directory}/cache",
                '-d', 'opcache.validate_timestamps=0', '-d', 'opcache.file_update_protection=0', "{$directory}/load.php",
            ])));
        }

        expect($seen)->toBe(['old', 'new']);
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
});
