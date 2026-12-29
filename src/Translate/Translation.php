<?php

declare(strict_types=1);

namespace Phema\Translate;

use Phema\Model\Problem;

/**
 * The content of a schema file, and why it may not be written. It comes from
 * Translator::translate(Database, TypeMap, Ignore, string $driver), where the
 * driver is that of the connection that was read.
 */
final readonly class Translation
{
    /**
     * @param  list<TableCalls>  $tables  In file order.
     * @param  list<string>  $migrations
     * @param  list<Problem>  $problems
     * @param  list<string>  $leftOut  Keys "ignore" matched; an ignored table is listed without its parts.
     * @param  int  $unprefixedTables  As counted in Database.
     */
    public function __construct(
        public array $tables,
        public array $migrations,
        public array $problems,
        public array $leftOut,
        public int $unprefixedTables,
    ) {}
}
