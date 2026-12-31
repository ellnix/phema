<?php

declare(strict_types=1);

namespace Phema\Load;

use Closure;
use Illuminate\Database\Connection;

/**
 * What one load still has to add, verify and put back once its tables are made.
 */
final class PendingKeys
{
    /** @var list<PendingKey> In the order of the file, which is the order they are added in. */
    public array $keys = [];

    /** @var list<LoadBlueprint> For each MariaDB table with unique "using hash" indexes, what puts them back. */
    public array $hashes = [];

    /** @var array<string, array{Closure(string): string, array<string, true>}> Folding and the awaited tables, by connection. */
    private array $awaited = [];

    public function __construct(
        /** Nothing is sent: tables are only compiled and checked. */
        public readonly bool $dryRun = false,
    ) {}

    /**
     * Whether a key of a table that was there before the load names this one.
     * Asked first before the load creates anything on the connection, so that
     * none of its own keys count.
     */
    public function awaits(Connection $connection, string $table): bool
    {
        $name = (string) $connection->getName();

        if (! isset($this->awaited[$name])) {
            $this->awaited[$name] = [MySqlKeyCheck::folder($connection), array_fill_keys(MySqlKeyCheck::targets($connection), true)];
        }

        [$fold, $tables] = $this->awaited[$name];

        return isset($tables[$fold($connection->getTablePrefix().$table)]);
    }
}
