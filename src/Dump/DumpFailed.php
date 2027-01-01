<?php

declare(strict_types=1);

namespace Phema\Dump;

use Phema\Model\Problem;
use Phema\Translate\Translation;
use RuntimeException;

/**
 * The database holds something the schema file cannot describe. The message is
 * the whole report, so that auto-dump can show it as it is.
 */
final class DumpFailed extends RuntimeException
{
    public function __construct(
        public readonly Translation $translation,
        string $path,
        string $driver,
    ) {
        $keys = array_map(fn (Problem $problem): string => self::visible($problem->key()), $translation->problems);
        $width = max([0, ...array_map(mb_strwidth(...), $keys)]);
        $lines = array_map(
            fn (string $key, Problem $problem): string => '  '.$key.str_repeat(' ', $width - mb_strwidth($key) + 3).self::visible($problem->reason),
            $keys,
            $translation->problems,
        );
        $count = count($keys);

        parent::__construct(implode("\n", [
            "Phema cannot describe {$count} ".($count === 1 ? 'part' : 'parts')." of this database. {$path} was not changed.",
            '',
            ...$lines,
            '',
            'To leave them out, add these keys to "ignore" in config/phema.php.',
            // Laravel's has none for SQL Server, where it only throws.
            ...($driver === 'sqlsrv' ? [] : ["If your application depends on them, use Laravel's schema:dump instead."]),
        ]));
    }

    /**
     * A name may hold a newline or a terminal escape, which would break the list.
     */
    public static function visible(string $text): string
    {
        return addcslashes($text, "\0..\37\177");
    }
}
