<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Phema\Dump\Dumper;
use Phema\Dump\DumpFailed;
use Phema\Engines as PhemaEngines;
use Phema\Read\SqlServerInspector;
use Phema\Tests\Support\Ddl;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\FakeTypeMap;
use Phema\Tests\Support\TestDatabase;

/*
 * A failed dump points to Laravel's schema:dump, which SQL Server does not have.
 */

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');

foreach ($plan->run as $engine) {
    it("advises schema:dump on {$engine} only where Laravel has one", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            // Phema does not register SQL Server yet.
            if ($engine === 'sqlsrv') {
                app()->instance(PhemaEngines::class, new PhemaEngines(['sqlsrv' => [SqlServerInspector::class, FakeTypeMap::class]]));
            }

            config(['phema.schema_file' => sys_get_temp_dir()."/{$database->name}.failed.php", 'phema.dumps_enabled' => true]);
            $connection = DB::connection($database->connection);
            Ddl::run($connection, 'create view monthly_report as select 1 as one');
            $message = '';

            try {
                app(Dumper::class)->dump($connection);
            } catch (DumpFailed $failure) {
                $message = $failure->getMessage();
            }

            expect($message)->toContain('view:monthly_report')->toContain('add these keys to "ignore"')
                ->and(str_contains($message, 'schema:dump'))->toBe($engine !== 'sqlsrv');
        } finally {
            $database->drop();
        }
    });
}

foreach ($plan->skip as $engine => $reason) {
    it("advises schema:dump on {$engine} only where Laravel has one")->skip($reason);
}
