<?php

declare(strict_types=1);

namespace Phema\Load;

use PDOException;
use RuntimeException;
use Throwable;

final class LoadFailed extends RuntimeException
{
    /**
     * @param  string  $reason  What went wrong, without advice that not every command can give.
     */
    private function __construct(
        public readonly string $reason,
        ?string $advice = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($advice === null ? $reason : "{$reason} {$advice}", 0, $previous);
    }

    public static function noBackslashEscapes(): self
    {
        return new self(
            'Phema cannot load while NO_BACKSLASH_ESCAPES is enabled: defaults and comments would be corrupted. '
            .'Disable that SQL mode and try again.'
        );
    }

    public static function prefix(): self
    {
        return new self(
            'Before PHP 8.4, PDO rewrites a "?" or ":" in the table prefix, which could reach another table. '
            .'Use another prefix, or PHP 8.4 or later.'
        );
    }

    public static function currentSchema(string $engine, string $function): self
    {
        return new self("Phema cannot load on {$engine} because {$function} is null.");
    }

    public static function unnamedDatabase(string $connection): self
    {
        return new self(
            "Phema does not load into a database that SQL Server picks. Set \"database\" on the [{$connection}] connection."
        );
    }

    public static function systemDatabase(string $database, string $connection): self
    {
        return new self(
            "Phema does not load into the system database [{$database}] of SQL Server. "
            ."Set \"database\" on the [{$connection}] connection to a database of your own."
        );
    }

    /**
     * A dump refuses with it too, being a failure that commands print as it is.
     */
    public static function attribute(string $reason, ?Throwable $previous = null): self
    {
        return new self($reason, null, $previous);
    }

    public static function forDefinition(Throwable $previous): self
    {
        return new self("Phema could not run the schema file: {$previous->getMessage()}", previous: $previous);
    }

    public static function forTable(string $table, string $driver, Throwable $previous): self
    {
        $reason = "Phema could not load table [{$table}]: {$previous->getMessage()}";
        $advice = null;

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $advice = 'MySQL and MariaDB cannot roll back the tables already created. '
                .'phema:setup:fresh drops every table; use it to start over only if that is acceptable.';
        }

        if ($driver === 'pgsql' && str_contains($previous->getMessage(), 'max_locks_per_transaction')) {
            $reason .= ' Increase PostgreSQL\'s max_locks_per_transaction and try again.';
        }

        // SQL Server's error 1785. Whether such a file is to be refused is decided here alone.
        if ($driver === 'sqlsrv' && $previous instanceof PDOException && ($previous->errorInfo[1] ?? null) === 1785) {
            $reason .= ' SQL Server does not allow a foreign key that closes a cycle or a second path of cascading actions, '
                .'also of a table to itself; the other engines do. Change the onDelete() or onUpdate() of the key it names.';
        }

        return new self($reason, $advice, $previous);
    }

    public static function transactionEnded(): self
    {
        return new self(
            'SQL Server ended the transaction before the load was done, as XACT_ABORT or a DDL trigger can, '
            .'and the schema file went on. What it made after that may have stayed.'
        );
    }

    /**
     * @param  list<string>  $indexes
     */
    public static function forHashIndexes(string $table, array $indexes, Throwable $previous): self
    {
        $names = implode(', ', $indexes);

        return new self(
            "Phema could not make the unique indexes [{$names}] of table [{$table}] \"using hash\": {$previous->getMessage()} "
            .'MariaDB refuses this where a foreign key has no other index to use. '
            .'The tables were created and stay, and no migrations were recorded.',
            'phema:setup:fresh drops every table; use it to start over only if that is acceptable.',
            $previous,
        );
    }

    /**
     * @param  list<string>  $failures  One for each key, naming its table and it.
     */
    public static function forForeignKeys(array $failures): self
    {
        return new self(
            'Phema could not verify these foreign keys: '.implode('; ', $failures).'. '
            .'The tables were created and stay, and no migrations were recorded.',
            'phema:setup:fresh drops every table; use it to start over only if that is acceptable.',
        );
    }

    public static function forMigrations(string $driver, Throwable $previous): self
    {
        $reason = "Phema could not record the migration names: {$previous->getMessage()}";
        $advice = null;

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $advice = 'The table structure is already loaded and no partial name log was kept. '
                .'phema:setup:fresh drops every table; use it to start over only if that is acceptable.';
        }

        return new self($reason, $advice, $previous);
    }
}
