<?php

declare(strict_types=1);

namespace Phema\Dump;

use Phema\Translate\Translation;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * What a dump says it did not put into the file, for phema:dump and auto-dump.
 */
final class DumpSummary
{
    /**
     * @return list<string> Escaped for console output.
     */
    public static function lines(Translation $translation, string $prefix): array
    {
        $lines = [];

        if ($translation->leftOut !== []) {
            $lines[] = 'Left out by "ignore":';

            foreach ($translation->leftOut as $key) {
                $lines[] = '  '.OutputFormatter::escape(DumpFailed::visible($key));
            }
        }

        $count = $translation->unprefixedTables;

        if ($count > 0) {
            $lines[] = "{$count} ".($count === 1 ? 'table' : 'tables')." without the [{$prefix}] prefix ".($count === 1 ? 'is' : 'are').' not in the file.';
        }

        return $lines;
    }
}
