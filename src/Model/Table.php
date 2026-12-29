<?php

declare(strict_types=1);

namespace Phema\Model;

/**
 * The comment, engine and collation are null when the loader produces the same
 * value without being told, so that the file stays portable.
 */
final readonly class Table
{
    /**
     * @param  list<Column>  $columns  In physical order.
     * @param  list<Index>  $indexes  Including the primary key.
     * @param  list<ForeignKey>  $foreignKeys
     */
    public function __construct(
        public string $name,
        public array $columns,
        public array $indexes,
        public array $foreignKeys,
        public ?string $comment,
        public ?string $engine,
        public ?string $collation,
    ) {}
}
