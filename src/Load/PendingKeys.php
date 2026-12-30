<?php

declare(strict_types=1);

namespace Phema\Load;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\ForeignKeyDefinition;

/**
 * What one load still has to know about its foreign keys once their tables are
 * made.
 */
final class PendingKeys
{
    /** @var list<PendingKey> In the order of the file, which is the order they would be added in. */
    public array $keys = [];

    /**
     * What each table's create statement indexes, by index name; "PRIMARY" for the primary key.
     *
     * @var array<string, array<string, list<string>>>
     */
    public array $indexes = [];

    public function add(Connection $connection, string $table, ForeignKeyDefinition $definition): void
    {
        $this->keys[] = new PendingKey($connection, $table, $definition);
    }

    /**
     * Whether an index of the table starts with the columns, so that a key over
     * them makes no index of its own.
     *
     * @param  list<string>  $columns
     */
    public function covers(string $table, array $columns): bool
    {
        foreach ($this->indexes[$table] ?? [] as $indexed) {
            if (array_slice($indexed, 0, count($columns)) === $columns) {
                return true;
            }
        }

        return false;
    }
}
