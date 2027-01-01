<?php

declare(strict_types=1);

namespace Phema;

use Illuminate\Database\Connection;
use LogicException;

/**
 * How the server compares names. With lower_case_table_names set, as on Windows
 * and macOS, MySQL and MariaDB ignore case in table names, and SQL Server does so
 * under most collations. A name from the config or the schema file then need
 * not be spelt as the server reports it.
 *
 * An instance serves one dump, load or command: the server behind a connection
 * can be another one the next time.
 */
final class ServerNames
{
    private ?bool $folds = null;

    /** @var ?array<string, string> The letters the server lowercases, outside ASCII on MySQL and MariaDB. */
    private ?array $letters = null;

    /** @var array<array-key, string> */
    private array $lowered = [];

    public function __construct(public readonly Connection $connection) {}

    /**
     * Whether table names are compared without case.
     */
    public function folds(): bool
    {
        if ($this->folds !== null || ! in_array($this->connection->getDriverName(), ['mysql', 'mariadb', 'sqlsrv'], true)) {
            return $this->folds ?? false;
        }

        // A pretended query answers nothing: it says nothing about the server.
        if ($this->connection->pretending()) {
            return false;
        }

        return $this->folds = $this->connection->getDriverName() === 'sqlsrv' ? $this->collationFolds() : $this->settingFolds();
    }

    private function settingFolds(): bool
    {
        return match ($this->connection->scalar('select @@lower_case_table_names', [], false)) {
            0, '0' => false,
            1, '1', 2, '2' => true,
            default => throw new LogicException('The server did not say its lower_case_table_names.'),
        };
    }

    /**
     * Asked of the collation that compares the database's names, which for a
     * contained database is not the database's own.
     */
    private function collationFolds(): bool
    {
        return match ($this->connection->scalar("select iif(N'a' collate catalog_default = N'A', 1, 0)", [], false)) {
            0, '0' => false,
            1, '1' => true,
            default => throw new LogicException('The server did not say whether its names ignore case.'),
        };
    }

    /**
     * What two spellings of one table name have in common.
     */
    public function fold(string $name): string
    {
        return $this->folds() ? $this->lower($name) : $name;
    }

    /**
     * Without a query where the two are spelt alike.
     */
    public function same(string $name, string $other): bool
    {
        return $name === $other || $this->fold($name) === $this->fold($other);
    }

    /**
     * @return ?string The name without the prefix, null when it does not have it.
     */
    public function unprefixed(string $name, string $prefix): ?string
    {
        if (str_starts_with($name, $prefix)) {
            return substr($name, strlen($prefix));
        }

        // The prefix is as long in either case.
        $length = mb_strlen($prefix, 'UTF-8');

        return $this->same(mb_substr($name, 0, $length, 'UTF-8'), $prefix) ? mb_substr($name, $length, null, 'UTF-8') : null;
    }

    /**
     * Lower case as the server has it, which PHP's is not for every letter.
     * MySQL and MariaDB compare column names this way whatever the setting. On
     * SQL Server even ASCII depends on the collation: a Turkish one does not
     * have "i" for the small "I".
     */
    public function lower(string $name): string
    {
        $sqlServer = $this->connection->getDriverName() === 'sqlsrv';

        // MySQL and MariaDB agree with PHP on ASCII, which needs no query.
        if (! $sqlServer && preg_match('/[^\x00-\x7F]/', $name) !== 1) {
            return strtolower($name);
        }

        return $this->lowered[$name] ??= strtr($sqlServer ? $name : strtolower($name), $this->letters ??= $this->serverLetters());
    }

    /**
     * All at once, so that the queries do not grow with the names. MySQL and
     * MariaDB lowercase none that PHP leaves alone; SQL Server does, so it is
     * asked about every one. Outside the basic plane none is looked at.
     *
     * @return array<string, string>
     */
    private function serverLetters(): array
    {
        $sqlServer = $this->connection->getDriverName() === 'sqlsrv';
        $letters = '';

        foreach ([...range($sqlServer ? 1 : 0x80, 0xD7FF), ...range(0xE000, 0xFFFF)] as $code) {
            $letter = mb_chr($code, 'UTF-8');
            $letters .= ! $sqlServer && mb_strtolower($letter, 'UTF-8') === $letter ? '' : $letter;
        }

        $lowered = mb_str_split($sqlServer ? $this->lowerOnSqlServer($letters) : $this->lowerOnMySql($letters), 1, 'UTF-8');
        $letters = mb_str_split($letters, 1, 'UTF-8');

        // The server folds one letter to one letter.
        if (count($lowered) !== count($letters)) {
            throw new LogicException('The server could not lowercase names.');
        }

        return array_diff_assoc(array_combine($letters, $lowered), array_combine($letters, $letters));
    }

    /** As hex both ways, so that the connection's character set plays no part. */
    private function lowerOnMySql(string $letters): string
    {
        $hex = $this->connection->scalar(
            'select hex(lower(convert(convert(unhex(?) using utf8mb4) using utf8mb3) collate utf8mb3_general_ci))',
            [bin2hex($letters)],
            false,
        );

        return is_string($hex) ? (string) hex2bin($hex) : '';
    }

    /**
     * As bytes both ways, UTF-16 as nvarchar has it: a bound string is damaged
     * where PDO emulates prepares.
     */
    private function lowerOnSqlServer(string $letters): string
    {
        $bytes = bin2hex(mb_convert_encoding($letters, 'UTF-16LE', 'UTF-8'));
        $hex = $this->connection->scalar(
            "select convert(varchar(max), convert(varbinary(max), lower(convert(nvarchar(max), 0x{$bytes}) collate catalog_default)), 2)",
            [],
            false,
        );

        return is_string($hex) ? mb_convert_encoding((string) hex2bin($hex), 'UTF-8', 'UTF-16LE') : '';
    }
}
