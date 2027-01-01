<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Phema\Tests\Support\Ddl;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

/*
 * A fixture that is only half run would be mirrored by the loaded database,
 * and the round trip would pass.
 */
$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');

foreach ($plan->run as $engine) {
    it("throws for an error in any statement of a script on {$engine}", function (string $script) use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $connection = DB::connection($database->connection);

            expect(fn () => Ddl::run($connection, $script))->toThrow(PDOException::class);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    })->with([
        'the first' => ['creat table a (x integer); create table b (x integer)'],
        'the second' => ['create table a (x integer); creat table b (x integer); create table c (x integer)'],
        'the last' => ['create table a (x integer); create table b (x integer); creat table c (x integer)'],
        'one that only fails when run' => ['create table a (x integer); create table a (x integer);'],
        // exec() on MySQL keeps quiet only after a statement that returns rows.
        'one after a statement that returns rows' => ['select 1; creat table a (x integer)'],
    ]);

    it("runs every statement of a script on {$engine}", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $connection = DB::connection($database->connection);
            Ddl::run($connection, "create table a (x integer);\ncreate table b (x integer);\n");

            expect($connection->getSchemaBuilder()->hasTable('b'))->toBeTrue();
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach ($plan->skip as $engine => $reason) {
    it("runs a script on {$engine}")->skip($reason);
}
