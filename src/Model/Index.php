<?php

declare(strict_types=1);

namespace Phema\Model;

final readonly class Index
{
    /**
     * @param  string  $name  The engine's name, or "primary" for a primary key that has none.
     * @param  list<string>  $columns  In index order.
     * @param  'primary'|'unique'|'index'|'fulltext'|'spatial'|'vector'  $kind
     * @param  ?string  $algorithm  Null when it is the one the engine picks by default.
     * @param  ?string  $language  Only for fulltext indexes.
     * @param  'immediate'|'deferred'|null  $deferrable  Null when not deferrable, else when it is checked initially.
     */
    public function __construct(
        public string $name,
        public array $columns,
        public string $kind,
        public ?string $algorithm,
        public ?string $language,
        public bool $nullsNotDistinct,
        public ?string $deferrable,
    ) {}
}
