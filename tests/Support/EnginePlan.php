<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

/**
 * The engines selected for this test run.
 */
final readonly class EnginePlan
{
    /**
     * @param  list<string>  $run
     * @param  array<string, string>  $skip
     */
    public function __construct(
        public array $run,
        public array $skip,
    ) {}
}
