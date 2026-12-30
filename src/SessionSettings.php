<?php

declare(strict_types=1);

namespace Phema;

use Closure;
use Illuminate\Database\Connection;

/**
 * A config, a role or a database can set a session up so that what is read or
 * loaded changes on the way. Reading and loading pin those settings, and then
 * give the connection back as it was, also after an error.
 */
final class SessionSettings
{
    private const array MYSQL_VARIABLES = ['character_set_client', 'character_set_results', 'collation_connection'];

    /** The file is UTF-8, and Laravel only doubles the quotes in its strings, so a backslash has to be ordinary. */
    private const array POSTGRES_LOADING = [
        'client_encoding' => 'UTF8',
        'standard_conforming_strings' => 'on',
    ];

    /** Reading also writes names, values and expressions as pg_dump does. */
    private const array POSTGRES_READING = self::POSTGRES_LOADING + [
        'quote_all_identifiers' => 'off',
        'datestyle' => 'ISO',
        'intervalstyle' => 'postgres',
        'timezone' => 'UTC',
        'extra_float_digits' => '3',
        'bytea_output' => 'hex',
    ];

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function reading(Connection $connection, Closure $work): mixed
    {
        return match ($connection->getDriverName()) {
            'mysql', 'mariadb' => self::utf8mb4($connection, $work),
            'pgsql' => self::postgres($connection, self::POSTGRES_READING, $work),
            default => $work(),
        };
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function loading(Connection $connection, Closure $work): mixed
    {
        return match ($connection->getDriverName()) {
            'pgsql' => self::postgres($connection, self::POSTGRES_LOADING, $work),
            default => self::reading($connection, $work),
        };
    }

    /**
     * Names, comments and defaults cross a MySQL or MariaDB connection in its
     * character set, so it is utf8mb4 whatever the config says.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private static function utf8mb4(Connection $connection, Closure $work): mixed
    {
        $selects = implode(', ', array_map(fn (string $name): string => "@@session.{$name} as {$name}", self::MYSQL_VARIABLES));
        $before = (array) $connection->selectOne("select {$selects}", [], false);
        $connection->statement('set names utf8mb4');

        try {
            return $work();
        } finally {
            $restore = implode(', ', array_map(fn (string $name): string => "{$name} = ?", self::MYSQL_VARIABLES));
            $connection->statement("set session {$restore}", array_map(fn (string $name): mixed => $before[$name] ?? null, self::MYSQL_VARIABLES));
        }
    }

    /**
     * In a transaction, which also keeps every read off a replica. A failure
     * rolls the settings back with everything else; success restores them, for
     * a caller whose own transaction goes on.
     *
     * @template T
     *
     * @param  array<string, string>  $settings
     * @param  Closure(): T  $work
     * @return T
     */
    private static function postgres(Connection $connection, array $settings, Closure $work): mixed
    {
        return $connection->transaction(function () use ($connection, $settings, $work): mixed {
            $selects = implode(', ', array_map(fn (string $name): string => "current_setting('{$name}') as {$name}", array_keys($settings)));
            $before = (array) $connection->selectOne("select {$selects}", [], false);
            self::set($connection, $settings);
            $result = $work();
            self::set($connection, $before);

            return $result;
        });
    }

    /**
     * @param  array<array-key, mixed>  $settings
     */
    private static function set(Connection $connection, array $settings): void
    {
        $calls = implode(', ', array_map(fn (int|string $name): string => "set_config('{$name}', ?, true)", array_keys($settings)));

        $connection->selectOne("select {$calls}", array_values($settings), false);
    }
}
