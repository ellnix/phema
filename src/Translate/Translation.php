<?php

declare(strict_types=1);

namespace Phema\Translate;

use Phema\Model\Problem;

/**
 * The content of a schema file, and why it may not be written.
 */
final readonly class Translation
{
    /**
     * @param  list<TableCalls>  $tables  In file order.
     * @param  list<string>  $migrations
     * @param  list<Problem>  $problems
     * @param  list<string>  $leftOut  Keys of everything "ignore" removed.
     */
    public function __construct(
        public array $tables,
        public array $migrations,
        public array $problems,
        public array $leftOut,
    ) {}
}
