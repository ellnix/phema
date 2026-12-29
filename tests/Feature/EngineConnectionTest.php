<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Phema\Tests\Support\Engines;

$plan = Engines::plan();

test('per-worktree database names use a hash of the worktree path, the Pest worker and a or b', function () {
    $a = Engines::databaseName('a');
    $b = Engines::databaseName('b');

    expect($a)->toMatch('/^phema_[0-9a-f]{12}_[A-Za-z0-9]+_a$/')
        ->and($b)->toMatch('/^phema_[0-9a-f]{12}_[A-Za-z0-9]+_b$/')
        ->and($a)->not->toBe($b)
        ->and(Engines::databaseName('a'))->toBe($a);
});

foreach ($plan->run as $engine) {
    test("connects to {$engine}", function () use ($engine) {
        $connection = "phema_{$engine}";
        $database = $engine === 'sqlite' ? ':memory:' : Engines::databaseName('a');

        config([
            "database.connections.{$connection}" => Engines::connectionConfig($engine, $database),
        ]);
        DB::purge($connection);

        if ($engine === 'sqlite') {
            expect(DB::connection($connection)->getPdo())->toBeInstanceOf(PDO::class);

            return;
        }

        $b = Engines::databaseName('b');

        Engines::dropDatabase($engine, $database);
        Engines::dropDatabase($engine, $b);
        Engines::createDatabase($engine, $database);
        Engines::createDatabase($engine, $b);

        try {
            foreach ([$database, $b] as $name) {
                config([
                    "database.connections.{$connection}" => Engines::connectionConfig($engine, $name),
                ]);
                DB::purge($connection);

                expect(DB::connection($connection)->getPdo())->toBeInstanceOf(PDO::class);
            }
        } finally {
            DB::purge($connection);

            Engines::dropDatabase($engine, $database);
            Engines::dropDatabase($engine, $b);
        }
    });
}

foreach ($plan->skip as $engine => $reason) {
    test("connects to {$engine}")->skip($reason);
}
