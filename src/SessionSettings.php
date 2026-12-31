<?php

declare(strict_types=1);

namespace Phema;

use Closure;
use Illuminate\Database\Connection;
use PDO;
use PDOException;
use Phema\Load\LoadFailed;

/**
 * A config, a role or a database can set a session up so that what is read or
 * loaded changes on the way, and so can PDO's own attributes. Reading and
 * loading pin those settings, and then give the connection back as it was, also
 * after an error.
 */
final class SessionSettings
{
    /** PDO turns NULL and the empty string into each other, and renames columns, where told to. */
    private const array PDO_ATTRIBUTES = [
        PDO::ATTR_ORACLE_NULLS => PDO::NULL_NATURAL,
        PDO::ATTR_CASE => PDO::CASE_NATURAL,
    ];

    private const array PDO_ATTRIBUTE_NAMES = [
        PDO::ATTR_ORACLE_NULLS => 'PDO::ATTR_ORACLE_NULLS',
        PDO::ATTR_CASE => 'PDO::ATTR_CASE',
    ];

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
        return self::fetching($connection, fn (): mixed => match ($connection->getDriverName()) {
            'mysql', 'mariadb' => self::utf8mb4($connection, $work),
            'pgsql' => self::postgres($connection, self::POSTGRES_READING, $work),
            default => $work(),
        });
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
            'pgsql' => self::fetching($connection, fn (): mixed => self::postgres($connection, self::POSTGRES_LOADING, $work)),
            default => self::reading($connection, $work),
        };
    }

    /**
     * Rows as the server sends them. Only the write connection's PDO is set,
     * which Phema reads through; a read connection answers it single values
     * such as counts, which no attribute changes.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function fetching(Connection $connection, Closure $work): mixed
    {
        // A first query of Laravel's connects, or replaces a connection that was lost,
        // with its usual errors. A new PDO has the config's attributes again.
        if ($connection->getRawPdo() instanceof Closure || self::altered($connection->getPdo()) !== []) {
            $connection->selectOne('select 1', [], false);
        }

        $pdo = $connection->getPdo();
        $changed = [];

        try {
            foreach (self::altered($pdo) as $attribute => $value) {
                self::naturalise($pdo, $attribute);
                $changed[$attribute] = $value;
            }

            return $work();
        } finally {
            foreach ($changed as $attribute => $value) {
                $pdo->setAttribute($attribute, $value);
            }
        }
    }

    /**
     * Where PDO will not, rows could be misread and make a wrong file, so
     * nothing is read.
     */
    private static function naturalise(PDO $pdo, int $attribute): void
    {
        $message = 'PDO will not change '.self::PDO_ATTRIBUTE_NAMES[$attribute].', with which Phema could misread '
            ."the database. Remove it from the connection's options.";

        try {
            $set = $pdo->setAttribute($attribute, self::PDO_ATTRIBUTES[$attribute]);
        } catch (PDOException $exception) {
            throw LoadFailed::attribute($message, $exception);
        }

        if (! $set) {
            throw LoadFailed::attribute($message);
        }
    }

    /**
     * A driver that will not tell a value is taken to have the natural one, as
     * nothing shows that it was changed.
     *
     * @return array<int, int> The values the PDO has instead of the natural ones.
     */
    private static function altered(PDO $pdo): array
    {
        $altered = [];

        foreach (self::PDO_ATTRIBUTES as $attribute => $natural) {
            try {
                $value = $pdo->getAttribute($attribute);
            } catch (PDOException) {
                continue;
            }

            // Anything but a number is PDO saying that it cannot tell.
            if (is_int($value) && $value !== $natural) {
                $altered[$attribute] = $value;
            }
        }

        return $altered;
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
