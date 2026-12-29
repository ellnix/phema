<?php

declare(strict_types=1);

namespace Phema;

use Closure;
use Illuminate\Database\Connection;

/**
 * Names, comments and defaults cross a MySQL or MariaDB connection in its
 * character set. Reading and loading use utf8mb4 whatever the config says, so
 * that nothing changes on the way, and then give the connection back as it was.
 */
final class MySqlTransport
{
    private const array VARIABLES = ['character_set_client', 'character_set_results', 'collation_connection'];

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function utf8mb4(Connection $connection, Closure $work): mixed
    {
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $work();
        }

        $selects = implode(', ', array_map(fn (string $name): string => "@@session.{$name} as {$name}", self::VARIABLES));
        $before = (array) $connection->selectOne("select {$selects}", [], false);
        $connection->statement('set names utf8mb4');

        try {
            return $work();
        } finally {
            $restore = implode(', ', array_map(fn (string $name): string => "{$name} = ?", self::VARIABLES));
            $connection->statement("set session {$restore}", array_map(fn (string $name): mixed => $before[$name] ?? null, self::VARIABLES));
        }
    }
}
