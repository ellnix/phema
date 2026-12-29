<?php

declare(strict_types=1);

namespace Phema\Translate;

/**
 * The body of one Schema::create().
 */
final readonly class TableCalls
{
    /**
     * @param  list<list<Call>>  $lines  Each is one "$table->" chain, in file order.
     */
    public function __construct(
        public string $name,
        public array $lines,
    ) {}
}
