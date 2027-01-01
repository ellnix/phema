<?php

declare(strict_types=1);

use Phema\Tests\Support\Engines;
use Phema\Tests\Support\RoundTrip;
use Phema\Tests\Support\SqlServerEngine;

/*
 * Every file in tests/Fixtures/<engine>/ is raw DDL that must survive a round
 * trip. A file in its problems/ directory must fail to dump, with exactly the
 * keys its "-- problem: <key>" lines name.
 */
// Until the release that supports it, only a test registers SQL Server.
beforeEach(fn () => SqlServerEngine::register());

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');
$fixtures = fn (string $directory): array => glob(dirname(__DIR__)."/Fixtures/{$directory}/*.sql") ?: [];

foreach ($plan->run as $engine) {
    foreach ($fixtures($engine) as $fixture) {
        it("round-trips {$engine}/".basename($fixture), function () use ($engine, $fixture) {
            $result = RoundTrip::of($engine, (string) file_get_contents($fixture));

            expect($result['snapshots'][1])->toBe($result['snapshots'][0])
                ->and($result['files'][1])->toBe($result['files'][0]);
        });
    }

    foreach ($fixtures("{$engine}/problems") as $fixture) {
        it("reports the problems of {$engine}/".basename($fixture), function () use ($engine, $fixture) {
            $ddl = (string) file_get_contents($fixture);
            preg_match_all('/^-- problem: (.+)$/m', $ddl, $expected);
            sort($expected[1]);

            expect($expected[1])->not->toBe([])
                ->and(RoundTrip::problems($engine, $ddl))->toBe($expected[1]);
        });
    }
}
