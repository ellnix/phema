<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;
use Phema\Tests\Support\VersionExpectations;

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');

test('per-worktree database names use a hash of the worktree path, the Pest worker and a or b', function () {
    $root = realpath(dirname(__DIR__, 2));
    expect($root)->toBeString();
    $hash = substr(hash('sha256', (string) $root), 0, 12);

    $a = Engines::databaseName('a');
    $b = Engines::databaseName('b');

    expect(str_starts_with($a, "phema_{$hash}_"))->toBeTrue()
        ->and(str_starts_with($b, "phema_{$hash}_"))->toBeTrue()
        ->and($a)->toMatch('/^phema_[0-9a-f]{12}_[A-Za-z0-9]+_a$/')
        ->and($b)->toMatch('/^phema_[0-9a-f]{12}_[A-Za-z0-9]+_b$/')
        ->and($a)->not->toBe($b)
        ->and(Engines::databaseName('a'))->toBe($a);
});

test('database names include the Pest worker from TEST_TOKEN', function () {
    $original = getenv('TEST_TOKEN');

    try {
        putenv('TEST_TOKEN=37');
        $name = Engines::databaseName('a');

        expect(str_ends_with($name, '_37_a'))->toBeTrue();
    } finally {
        if ($original === false) {
            putenv('TEST_TOKEN');
        } else {
            putenv("TEST_TOKEN={$original}");
        }
    }
});

test('database helpers reject invalid suffixes and identifiers', function () {
    expect(fn () => Engines::databaseName('c'))->toThrow(InvalidArgumentException::class, 'Database suffix');
    expect(fn () => Engines::createDatabase('sqlite', 'bad/name'))->toThrow(InvalidArgumentException::class, 'Invalid database name');
    expect(fn () => Engines::dropDatabase('sqlite', 'bad name'))->toThrow(InvalidArgumentException::class, 'Invalid database name');
});

test('cleanup attempts every database drop', function () {
    $good = TestDatabase::fresh('sqlite', 'b');
    $bad = new TestDatabase('sqlite', 'a', 'bad/name', 'phema_sqlite_bad');

    try {
        expect(fn () => TestDatabase::dropAll([$bad, $good]))
            ->toThrow(InvalidArgumentException::class, 'Invalid database name');

        expect(is_file(Engines::sqliteDatabasePath($good->name)))->toBeFalse();
    } finally {
        TestDatabase::dropAll([$good]);
    }
});

foreach ($plan->run as $engine) {
    test("connects to {$engine}", function () use ($engine) {
        $databases = [];

        try {
            $a = TestDatabase::fresh($engine, 'a');
            $databases[] = $a;
            $b = TestDatabase::fresh($engine, 'b');
            $databases[] = $b;

            expect($a->currentDatabaseName())->toBe($a->name)
                ->and($b->currentDatabaseName())->toBe($b->name)
                ->and($a->connection)->not->toBe($b->connection)
                ->and(Schema::connection($a->connection)->hasTable('phema_probe'))->toBeFalse()
                ->and(Schema::connection($b->connection)->hasTable('phema_probe'))->toBeFalse();

            Schema::connection($a->connection)->create('phema_probe', function (Blueprint $table): void {
                $table->id();
            });

            expect(Schema::connection($a->connection)->hasTable('phema_probe'))->toBeTrue()
                ->and(Schema::connection($b->connection)->hasTable('phema_probe'))->toBeFalse();

            $expectations = VersionExpectations::fromEnvironment();

            $expectedLaravel = $expectations->laravelMajor();
            if ($expectedLaravel !== null) {
                expect(explode('.', Application::VERSION)[0])->toBe($expectedLaravel);
            }

            if ($engine !== 'sqlite') {
                $version = $a->serverVersion();

                if ($engine === 'mysql') {
                    expect(str_contains($version, 'MariaDB'))->toBeFalse();
                } elseif ($engine === 'mariadb') {
                    expect(str_contains($version, 'MariaDB'))->toBeTrue();
                }

                $expectedServer = $expectations->serverVersion($engine);
                if ($expectedServer !== null) {
                    expect(str_starts_with($version, $expectedServer.'.'))->toBeTrue();
                }

                $expectedFolding = $expectations->lowerCaseTableNames();
                if ($expectedFolding !== null && in_array($engine, ['mysql', 'mariadb'], true)) {
                    $folding = DB::connection($a->connection)->scalar('select concat(@@lower_case_table_names)');
                    expect($folding)->toBe($expectedFolding);
                }
            }
        } finally {
            TestDatabase::dropAll($databases);
        }
    });
}

foreach ($plan->skip as $engine => $reason) {
    test("connects to {$engine}")->skip($reason);
}
