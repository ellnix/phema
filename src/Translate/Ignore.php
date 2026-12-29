<?php

declare(strict_types=1);

namespace Phema\Translate;

use Illuminate\Support\Str;

/**
 * The "ignore" config: patterns for the keys of what to leave out.
 */
final readonly class Ignore
{
    /**
     * @param  list<string>  $patterns  Matched with Str::is().
     */
    public function __construct(
        private array $patterns,
    ) {}

    public function matches(string $key): bool
    {
        return Str::is($this->patterns, $key);
    }
}
