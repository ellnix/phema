<?php

declare(strict_types=1);

namespace Phema;

use Illuminate\Database\Connection;

/**
 * Before PHP 8.4, one parser looks for parameters in every prepared statement.
 * It takes a backslash for an escape everywhere and does not know backticks, so
 * it can lose track of strings and names and rewrite a "?" or ":x" in them.
 */
final class PdoParser
{
    public static function misreads(Connection $connection, string $sql): bool
    {
        return PHP_VERSION_ID < 80400
            && in_array($connection->getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)
            && strpbrk($sql, '?:') !== false;
    }

    /**
     * Laravel's own queries put the prefix into table names, between backticks
     * on MySQL and MariaDB. PostgreSQL's double quotes are understood.
     */
    public static function misreadsPrefix(Connection $connection): bool
    {
        return $connection->getDriverName() !== 'pgsql' && self::misreads($connection, $connection->getTablePrefix());
    }
}
