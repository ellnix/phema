<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

/*
 * Phema does not support SQL Server yet. This is what holds until it does.
 */

$plan = Engines::only('sqlsrv');

foreach ($plan->run as $engine) {
    test("a {$engine} test database is emptied when made again and gone once dropped, with another session in it", function () use ($engine) {
        $first = TestDatabase::fresh($engine);

        try {
            Schema::connection($first->connection)->create('left_behind', fn (Blueprint $table) => $table->id());
            // A session that stays, as an interrupted run leaves one.
            config([
                'database.connections.other' => Engines::connectionConfig($engine, $first->name),
                'database.connections.master' => Engines::connectionConfig($engine, 'master'),
            ]);
            $other = DB::connection('other');
            $other->select('select 1');

            $again = TestDatabase::fresh($engine);

            expect(Schema::connection($again->connection)->hasTable('left_behind'))->toBeFalse();

            $other->reconnect();
            $other->select('select 1');
            $again->drop();

            expect(DB::connection('master')->scalar('select db_id(?)', [$first->name]))->toBeNull();
        } finally {
            DB::purge('other');
            DB::purge('master');
            $first->drop();
        }
    });

    test("phema:dump refuses {$engine} and leaves the old file alone", function () use ($engine) {
        $database = TestDatabase::fresh($engine);
        $path = sys_get_temp_dir().'/'.$database->name.'.refused.php';

        try {
            Schema::connection($database->connection)->create('users', fn (Blueprint $table) => $table->id());
            file_put_contents($path, 'the old file');
            config(['phema.schema_file' => $path, 'phema.dumps_enabled' => true]);

            expect(Artisan::call('phema:dump', ['--database' => $database->connection]))->toBe(1)
                ->and(Artisan::output())->toContain('Phema does not support the [sqlsrv] database driver.')
                ->and(file_get_contents($path))->toBe('the old file');
        } finally {
            is_file($path) && unlink($path);
            $database->drop();
        }
    });
}

foreach ($plan->skip as $engine => $reason) {
    test("phema:dump refuses {$engine} and leaves the old file alone")->skip($reason);
}
