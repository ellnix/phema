<?php

declare(strict_types=1);

namespace Phema;

use Illuminate\Database\Connection;
use LogicException;

/**
 * How the server compares names. With lower_case_table_names set, as on Windows
 * and macOS, MySQL and MariaDB ignore case in table names, and a name from the
 * config or the schema file need not be spelt as the server reports it.
 *
 * An instance serves one dump, load or command: the server behind a connection
 * can be another one the next time.
 */
final class ServerNames
{
    private ?bool $folds = null;

    /** @var ?array<string, string> The letters outside ASCII that the server lowercases. */
    private ?array $letters = null;

    /** @var array<array-key, string> */
    private array $lowered = [];

    public function __construct(public readonly Connection $connection) {}

    /**
     * Whether table names are compared without case.
     */
    public function folds(): bool
    {
        if ($this->folds !== null || ! in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $this->folds ?? false;
        }

        // A pretended query answers nothing: it says nothing about the server.
        if ($this->connection->pretending()) {
            return false;
        }

        $setting = $this->connection->scalar('select @@lower_case_table_names', [], false);

        return $this->folds = match ($setting) {
            0, '0' => false,
            1, '1', 2, '2' => true,
            default => throw new LogicException('The server did not say its lower_case_table_names.'),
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
     * Lower case as MySQL and MariaDB have it, which PHP's is not for every
     * letter. They compare column names this way whatever the setting.
     */
    public function lower(string $name): string
    {
        // Both agree on ASCII, which needs no query.
        if (preg_match('/[^\x00-\x7F]/', $name) !== 1) {
            return strtolower($name);
        }

        return $this->lowered[$name] ??= strtr(strtolower($name), $this->letters ??= $this->serverLetters());
    }

    /**
     * All at once, so that the queries do not grow with the names. The server
     * lowercases none that PHP leaves alone, and names hold none outside the
     * basic plane.
     *
     * @return array<string, string>
     */
    private function serverLetters(): array
    {
        $letters = '';

        foreach ([...range(0x80, 0xD7FF), ...range(0xE000, 0xFFFF)] as $code) {
            $letter = mb_chr($code, 'UTF-8');
            $letters .= mb_strtolower($letter, 'UTF-8') === $letter ? '' : $letter;
        }

        // As hex both ways, so that the connection's character set plays no part.
        $hex = $this->connection->scalar(
            'select hex(lower(convert(convert(unhex(?) using utf8mb4) using utf8mb3) collate utf8mb3_general_ci))',
            [bin2hex($letters)],
            false,
        );
        $lowered = is_string($hex) ? mb_str_split((string) hex2bin($hex), 1, 'UTF-8') : [];
        $letters = mb_str_split($letters, 1, 'UTF-8');

        // The server folds one letter to one letter.
        if (count($lowered) !== count($letters)) {
            throw new LogicException('The server could not lowercase names.');
        }

        return array_diff_assoc(array_combine($letters, $lowered), array_combine($letters, $letters));
    }
}
