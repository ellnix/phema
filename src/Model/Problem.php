<?php

declare(strict_types=1);

namespace Phema\Model;

/**
 * Something the schema file cannot describe.
 *
 * Its key is what a user puts in "ignore", so it has to identify exactly one
 * thing. Whoever creates the problem (inspector, reader, type map or
 * translator) is responsible for that: $name must already be unambiguous.
 * An unnamed check is named by its position in the table definition ("1"),
 * an unnamed foreign key as described on ForeignKey, and exact duplicates,
 * such as overloaded functions, get "#2", "#3" and so on.
 *
 * Something that belongs to a table has the table set ("index:posts.title",
 * "option:posts.row_format"). A whole table, or an object outside any table,
 * has a null table ("table:posts", "partition:events", "view:report").
 *
 * Every problem about a primary key is "primary:posts": kind "primary", no
 * table, and the table's name as the name. The engine's name for the key
 * cannot be used, and "index:" patterns never match a primary key.
 *
 * Of the kinds with a null table, only "table", "partition" and "primary" name
 * a table, so only they are dropped along with an ignored table of that name.
 */
final readonly class Problem
{
    public function __construct(
        public string $kind,
        public ?string $table,
        public string $name,
        public string $reason,
    ) {}

    public function key(): string
    {
        $name = $this->table === null ? $this->name : "{$this->table}.{$this->name}";

        return "{$this->kind}:{$name}";
    }
}
