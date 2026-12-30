<?php

declare(strict_types=1);

namespace Phema\Load;

use Illuminate\Database\Connection;

/**
 * What one load still has to know about its foreign keys once their tables are
 * made.
 */
final class PendingKeys
{
    /** @var list<PendingKey> In the order of the file, which is the order they would be added in. */
    public array $keys = [];

    /**
     * The names of what each table's create statement indexes on MySQL and
     * MariaDB, by connection and table.
     *
     * @var array<string, array<string, list<string>>>
     */
    public array $indexes = [];

    /**
     * @return list<Connection> Those on which a create statement made a key.
     */
    public function unchecked(): array
    {
        $connections = [];

        foreach ($this->keys as $key) {
            if ($key->inline) {
                $connections[$key->connection->getName()] = $key->connection;
            }
        }

        return array_values($connections);
    }
}
