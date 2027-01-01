<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Dump\SchemaFile;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;

/**
 * Loads the dump of another engine. SQL Server allows no key that changes rows
 * of its own table, so there such a file is refused, and is loaded once the
 * action is taken out by hand.
 */
final class PortableLoad
{
    public static function of(TestDatabase $database, string $path, ?string $selfKey = null): void
    {
        $load = fn () => app(Loader::class)->load(DB::connection($database->connection), app(SchemaFile::class)->load());

        if ($database->engine === 'sqlsrv' && $selfKey !== null) {
            expect($load)->toThrow(LoadFailed::class, $selfKey)
                ->and(Schema::connection($database->connection)->hasTable('users'))->toBeFalse();

            $file = (string) file_get_contents($path);
            $changed = str_replace("->onDelete('set null')", '', $file);
            expect($changed)->not->toBe($file);
            file_put_contents($path, $changed);
        }

        $load();
    }
}
