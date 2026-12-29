<?php

declare(strict_types=1);

namespace Phema\Read;

/**
 * One token of SQLite DDL, or a parenthesised group of them.
 */
final readonly class SqliteToken
{
    /**
     * @param  'blob'|'string'|'quoted'|'number'|'word'|'punct'|'group'  $kind
     * @param  string  $text  As written; for a group, what stands between its parentheses.
     * @param  list<self>  $children  Only of a group.
     */
    public function __construct(
        public string $kind,
        public string $text,
        public array $children = [],
    ) {}

    /** The word in lower case, so keywords compare; anything else as written. */
    public function keyword(): string
    {
        return $this->kind === 'word' ? strtolower($this->text) : $this->text;
    }

    /** As a name: without the quotes. */
    public function name(): string
    {
        if ($this->kind !== 'quoted' && $this->kind !== 'string') {
            return $this->text;
        }

        $quote = $this->text[0];
        $inner = substr($this->text, 1, -1);

        return $quote === '[' ? $inner : str_replace($quote.$quote, $quote, $inner);
    }

    public function is(string $kind, string $text): bool
    {
        return $this->kind === $kind && $this->text === $text;
    }
}
