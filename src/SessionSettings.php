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
        PDO::ATTR_EMULATE_PREPARES => 'PDO::ATTR_EMULATE_PREPARES',
        self::SQLSRV_ATTR_ENCODING => 'PDO::SQLSRV_ATTR_ENCODING',
    ];

    /** The driver's constants, which exist only where it is installed. */
    private const int SQLSRV_ATTR_ENCODING = 1000;

    private const int SQLSRV_ENCODING_UTF8 = 65001;

    /** Emulated prepares or another encoding turn characters in bound values into "?". */
    private const array SQLSRV_ATTRIBUTES = [
        PDO::ATTR_EMULATE_PREPARES => false,
        self::SQLSRV_ATTR_ENCODING => self::SQLSRV_ENCODING_UTF8,
    ];

    /**
     * Laravel writes names in double quotes into its checks, and SQL Server
     * refuses tables with persisted columns, or keeps a property on the table,
     * where these differ. With implicit transactions a statement would leave
     * one open.
     */
    private const array SQLSRV_SETTINGS = [
        'QUOTED_IDENTIFIER' => true,
        'ANSI_NULLS' => true,
        'ANSI_PADDING' => true,
        'ANSI_WARNINGS' => true,
        'CONCAT_NULL_YIELDS_NULL' => true,
        'NUMERIC_ROUNDABORT' => false,
        'IMPLICIT_TRANSACTIONS' => false,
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
            'sqlsrv' => self::sqlServer($connection, $work),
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
        $driver = $connection->getDriverName();

        if ($connection->getRawPdo() instanceof Closure || self::altered($connection->getPdo(), $driver) !== []) {
            $connection->selectOne('select 1', [], false);
        }

        $pdo = $connection->getPdo();
        $changed = [];

        try {
            foreach (self::altered($pdo, $driver) as $attribute => $value) {
                self::naturalise($pdo, $attribute, self::attributes($driver)[$attribute]);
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
    private static function naturalise(PDO $pdo, int $attribute, int|bool $natural): void
    {
        $message = 'PDO will not change '.self::PDO_ATTRIBUTE_NAMES[$attribute].', with which Phema could misread '
            ."the database. Remove it from the connection's options.";

        try {
            $set = $pdo->setAttribute($attribute, $natural);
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
     * @return array<int, int|bool> The values the PDO has instead of the natural ones.
     */
    private static function altered(PDO $pdo, string $driver): array
    {
        $altered = [];

        foreach (self::attributes($driver) as $attribute => $natural) {
            try {
                $value = $pdo->getAttribute($attribute);
            } catch (PDOException) {
                continue;
            }

            // Anything else than the kind of the natural value is PDO saying that it cannot tell.
            if (gettype($value) === gettype($natural) && $value !== $natural) {
                $altered[$attribute] = $value;
            }
        }

        return $altered;
    }

    /**
     * @return array<int, int|bool> The natural values.
     */
    private static function attributes(string $driver): array
    {
        return $driver === 'sqlsrv' ? self::PDO_ATTRIBUTES + self::SQLSRV_ATTRIBUTES : self::PDO_ATTRIBUTES;
    }

    /**
     * A rollback leaves a SET as it is, so the settings are put back after a
     * failure too. They are sent unprepared: from a prepared statement a SET is
     * gone when it ends.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private static function sqlServer(Connection $connection, Closure $work): mixed
    {
        // "IMPLICIT_TRANSACTIONS" is no property of the session, only a bit of @@options.
        $selects = implode(', ', array_map(
            fn (string $name): string => $name === 'IMPLICIT_TRANSACTIONS'
                ? "@@options & 2 as {$name}" : "cast(sessionproperty('{$name}') as int) as {$name}",
            array_keys(self::SQLSRV_SETTINGS),
        ));
        // Of the session that is changed, which with read servers is not the one a plain select asks.
        $before = (array) $connection->selectOne("select {$selects}", [], false);
        $changed = [];

        foreach (self::SQLSRV_SETTINGS as $name => $on) {
            if ((bool) ($before[$name] ?? null) !== $on) {
                $changed[$name] = $on;
            }
        }

        try {
            self::switch($connection, $changed);

            return $work();
        } finally {
            self::switch($connection, array_map(fn (bool $on): bool => ! $on, $changed));
        }
    }

    /**
     * @param  array<literal-string, bool>  $settings
     */
    private static function switch(Connection $connection, array $settings): void
    {
        foreach ($settings as $name => $on) {
            $connection->unprepared("set {$name} ".($on ? 'on' : 'off'));
        }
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
