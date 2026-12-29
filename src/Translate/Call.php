<?php

declare(strict_types=1);

namespace Phema\Translate;

/**
 * One method call of a chain.
 *
 * The PHP type of an argument decides how it is printed: whoever builds the
 * call passes an int only for a value that has to appear as an integer.
 */
final readonly class Call
{
    /**
     * @param  list<scalar|list<scalar>|Raw|null>  $arguments
     */
    public function __construct(
        public string $method,
        public array $arguments,
    ) {}
}
