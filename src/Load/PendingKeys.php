<?php

declare(strict_types=1);

namespace Phema\Load;

use Illuminate\Database\Connection;

/**
 * What one load still has to add and verify once its tables are made.
 */
final class PendingKeys
{
    /** @var list<PendingKey> In the order of the file, which is the order they are added in. */
    public array $keys = [];

    /** @var array<string, array{Connection, list<string>}> Those made on MySQL and MariaDB, by connection. */
    public array $tables = [];

    public function created(Connection $connection, string $table): void
    {
        $name = (string) $connection->getName();
        $this->tables[$name] ??= [$connection, []];
        $this->tables[$name][1][] = $table;
    }
}
