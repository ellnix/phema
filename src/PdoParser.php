<?php

declare(strict_types=1);

namespace Phema;

use Illuminate\Database\Connection;

/**
 * Before PHP 8.4, one parser looks for parameters in every prepared statement.
 * It takes a backslash for an escape everywhere and does not know backticks, so
 * it can lose track of strings and names and rewrite a "?" or ":x" in them.
 * SQL Server's driver has no parser of its own in any version, and that one
 * does not know names in brackets.
 */
final class PdoParser
{
    public static function misreads(Connection $connection, string $sql): bool
    {
        $misread = match ($connection->getDriverName()) {
            'pgsql', 'mysql', 'mariadb' => PHP_VERSION_ID < 80400,
            'sqlsrv' => true,
            default => false,
        };

        return $misread && strpbrk($sql, '?:') !== false;
    }

    /**
     * Laravel's own queries put the prefix into table names, between backticks
     * on MySQL and MariaDB. PostgreSQL's double quotes are understood, and so
     * are SQL Server's brackets around any prefix a project is likely to have.
     */
    public static function misreadsPrefix(Connection $connection): bool
    {
        return ! in_array($connection->getDriverName(), ['pgsql', 'sqlsrv'], true) && self::misreads($connection, $connection->getTablePrefix());
    }
}
