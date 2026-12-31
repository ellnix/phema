<?php

declare(strict_types=1);

namespace Phema\Load;

use Illuminate\Database\Connection;
use Phema\ServerNames;
use WeakMap;

/**
 * What one load still has to add, verify and put back once its tables are made.
 */
final class PendingKeys
{
    /** @var list<PendingKey> In the order of the file, which is the order they are added in. */
    public array $keys = [];

    /** @var list<LoadBlueprint> For each MariaDB table with unique "using hash" indexes, what puts them back. */
    public array $hashes = [];

    /** @var array<string, array<string, true>> The awaited tables, by connection. */
    private array $awaited = [];

    /** @var ?WeakMap<Connection, ServerNames> */
    private ?WeakMap $names = null;

    public function __construct(
        /** Nothing is sent: tables are only compiled and checked. */
        public readonly bool $dryRun = false,
    ) {}

    public function names(Connection $connection): ServerNames
    {
        $this->names ??= new WeakMap;

        return $this->names[$connection] ??= new ServerNames($connection);
    }

    /**
     * Whether a key of a table that was there before the load names this one.
     * Asked first before the load creates anything on the connection, so that
     * none of its own keys count.
     */
    public function awaits(Connection $connection, string $table): bool
    {
        $name = (string) $connection->getName();

        $this->awaited[$name] ??= array_fill_keys(MySqlKeyCheck::targets($this->names($connection)), true);

        return isset($this->awaited[$name][$this->names($connection)->fold($connection->getTablePrefix().$table)]);
    }
}
