<?php

declare(strict_types=1);

namespace Phema\Model;

/**
 * The comment, engine and collation are null when the loader produces the same
 * value without being told, so that the file stays portable. A table without a
 * comment has null, also where the engine reports ''.
 *
 * Laravel always adds the config's charset, so with a collation the translator
 * also prints charset(): the part before the first underscore.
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
