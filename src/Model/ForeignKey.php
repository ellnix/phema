<?php

declare(strict_types=1);

namespace Phema\Model;

/**
 * Only keys that stay inside the tables Phema reads. The reader reports a key
 * into another schema or an unprefixed table as a problem and leaves it out,
 * since its target cannot be told apart by name once the prefix is removed.
 *
 * A key is identified in "ignore" and in problems as "foreign:posts.<name>".
 * Without a name (SQLite), the part after the table is its columns and target,
 * "foreign:posts.user_id>users.id", with several columns joined by commas.
 * For the keys in the model the translator builds these names, and numbers
 * exact duplicates "#2", "#3". Engines may list keys in any order, so it first
 * sorts unnamed keys by columns, target, onDelete and onUpdate, never keeping
 * read order, and prints them in that order.
 *
 * An action is null when it is what the engine does when none is written. A
 * MariaDB server does not tell "restrict" and "no action" apart reliably, so
 * both are null there, except "no action" on delete where the server could not
 * add the key without it.
 */
final readonly class ForeignKey
{
    /**
     * @param  list<string>  $columns
     * @param  list<string>  $references  Columns of the target table, in the order of $columns. Never empty:
     *                                    where the key names none (SQLite), the reader takes the primary key.
     * @param  'cascade'|'restrict'|'set null'|'set default'|'no action'|null  $onUpdate
     * @param  'cascade'|'restrict'|'set null'|'set default'|'no action'|null  $onDelete
     * @param  'immediate'|'deferred'|null  $deferrable  Null when not deferrable, else when it is checked initially.
     */
    public function __construct(
        public ?string $name,
        public array $columns,
        public string $table,
        public array $references,
        public ?string $onUpdate,
        public ?string $onDelete,
        public ?string $deferrable,
        public bool $notValid,
    ) {}
}
