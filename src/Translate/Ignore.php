<?php

declare(strict_types=1);

namespace Phema\Translate;

use Closure;
use Illuminate\Support\Str;

/**
 * The "ignore" config: patterns for the keys of what to leave out.
 */
final readonly class Ignore
{
    /**
     * @param  list<string>  $patterns  Matched with Str::is().
     * @param  ?Closure(string): string  $fold  Set for a server that ignores case in names.
     */
    public function __construct(
        private array $patterns,
        private ?Closure $fold = null,
    ) {}

    public function matches(string $key): bool
    {
        return Str::is($this->patterns, $key)
            || ($this->fold !== null && Str::is(array_map($this->fold, $this->patterns), ($this->fold)($key)));
    }
}
