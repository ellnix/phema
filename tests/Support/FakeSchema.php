<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Closure;
use Phema\PhemaSchema;

/**
 * A schema defined in a test instead of read from a file.
 */
final class FakeSchema extends PhemaSchema
{
    /**
     * @param  Closure(): void  $definition
     * @param  list<string>  $migrations
     */
    public function __construct(
        private Closure $definition,
        private array $migrations = [],
    ) {}

    public function definition(): void
    {
        ($this->definition)();
    }

    public function migrations(): array
    {
        return $this->migrations;
    }
}
