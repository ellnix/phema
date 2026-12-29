<?php

declare(strict_types=1);

namespace Phema\Model;

final readonly class Index
{
    /**
     * @param  string  $name  The engine's name. SQLite's inline UNIQUE has a reserved name, so it gets the one
     *                        Laravel's Blueprint would give: lower case, prefixed only with "prefix_indexes".
     *                        For a primary key it is always "primary", whatever the engine calls it: names of
     *                        primary keys are not preserved, since PostgreSQL ignores them on load.
     * @param  list<string>  $columns  In index order.
     * @param  'primary'|'unique'|'index'|'fulltext'|'spatial'|'vector'  $kind
     * @param  ?string  $algorithm  Null when it is what the builder method for this kind creates
     *                              anyway.
     * @param  ?string  $language  Only for fulltext indexes; null for "english".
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
