<?php

declare(strict_types=1);

namespace Phema;

use Illuminate\Database\Connection;
use LogicException;
use WeakMap;

/**
 * How the server compares names. With lower_case_table_names set, as on Windows
 * and macOS, MySQL and MariaDB ignore case in table names, and a name from the
 * config or the schema file need not be spelt as the server reports it.
 */
final class ServerNames
{
    /** @var ?WeakMap<Connection, self> */
    private static ?WeakMap $known = null;

    private ?bool $folds = null;

    /** @var array<array-key, string> */
    private array $lowered = [];

    private function __construct(private readonly Connection $connection) {}

    public static function of(Connection $connection): self
    {
        self::$known ??= new WeakMap;

        return self::$known[$connection] ??= new self($connection);
    }

    /**
     * Whether table names are compared without case.
     */
    public function folds(): bool
    {
        return $this->folds ??= in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true)
            && ! in_array($this->connection->scalar('select @@lower_case_table_names', [], false), [0, '0'], true);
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

        // The server folds one letter to one letter.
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

        return $this->lowered[$name] ??= $this->serverLower($name);
    }

    private function serverLower(string $name): string
    {
        // As hex both ways, so that the connection's character set plays no part.
        $hex = $this->connection->scalar(
            'select hex(lower(convert(convert(unhex(?) using utf8mb4) using utf8mb3) collate utf8mb3_general_ci))',
            [bin2hex($name)],
            false,
        );

        return is_string($hex) && ($lower = hex2bin($hex)) !== false
            ? $lower
            : throw new LogicException("The server could not lowercase [{$name}].");
    }
}
