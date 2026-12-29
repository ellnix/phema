<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Closure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Phema\Dump\SchemaFile;
use Phema\Load\Loader;
use RuntimeException;

/**
 * Raw DDL through phema:dump and the loader, per section 8.1 of the design.
 * Needs an application, so only tests under Feature can use it.
 */
final class RoundTrip
{
    /**
     * Creates database A from the DDL, dumps it, loads the file into an empty B
     * and dumps B.
     *
     * @param  string|Closure(string): void  $setUp  DDL, or a callback given A's connection name.
     *                                               The first snapshot is what section 2.3 makes of A, the second is B as it is.
     * @return array{snapshots: array{array<array-key, mixed>, array<array-key, mixed>}, files: array{string, string}}
     */
    public static function of(string $engine, string|Closure $setUp): array
    {
        return self::withDatabases($engine, function (TestDatabase $a, TestDatabase $b, string $path) use ($setUp): array {
            if ($setUp instanceof Closure) {
                $setUp($a->connection);
            } else {
                DB::connection($a->connection)->getPdo()->exec($setUp);
            }

            $first = self::dump($a, $path);

            app(Loader::class)->load(DB::connection($b->connection), app(SchemaFile::class)->load());

            return [
                'snapshots' => [Snapshot::of($a, source: true), Snapshot::of($b)],
                'files' => [$first, self::dump($b, $path)],
            ];
        });
    }

    /**
     * The keys of the problems that stop the dump of this DDL, sorted.
     *
     * @return list<string>
     */
    public static function problems(string $engine, string $ddl): array
    {
        return self::withDatabases($engine, function (TestDatabase $a, TestDatabase $b, string $path) use ($ddl): array {
            DB::connection($a->connection)->getPdo()->exec($ddl);
            $exit = Artisan::call('phema:dump', ['--database' => $a->connection]);
            $output = Artisan::output();

            if ($exit !== 1 || is_file($path)) {
                throw new RuntimeException("Expected the dump to fail without writing, got exit code {$exit}:\n{$output}");
            }

            preg_match_all('/^  (\S.*?) {3}/m', $output, $keys);
            sort($keys[1]);

            return $keys[1];
        });
    }

    private static function dump(TestDatabase $database, string $path): string
    {
        $exit = Artisan::call('phema:dump', ['--database' => $database->connection]);
        $file = is_file($path) ? file_get_contents($path) : false;

        if ($exit !== 0 || $file === false) {
            throw new RuntimeException("phema:dump failed with exit code {$exit}:\n".Artisan::output());
        }

        return $file;
    }

    /**
     * @template T
     *
     * @param  callable(TestDatabase, TestDatabase, string): T  $test
     * @return T
     */
    private static function withDatabases(string $engine, callable $test): mixed
    {
        $databases = [];
        $path = sys_get_temp_dir().'/'.Engines::databaseName('a').'.schema.php';

        try {
            $a = $databases[] = TestDatabase::fresh($engine, 'a');
            $b = $databases[] = TestDatabase::fresh($engine, 'b');
            config(['phema.schema_file' => $path, 'phema.dumps_enabled' => true]);

            if (is_file($path)) {
                unlink($path);
            }

            return $test($a, $b, $path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }

            TestDatabase::dropAll($databases);
        }
    }
}
