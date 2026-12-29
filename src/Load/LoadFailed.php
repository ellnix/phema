<?php

declare(strict_types=1);

namespace Phema\Load;

use RuntimeException;
use Throwable;

final class LoadFailed extends RuntimeException
{
    public static function noBackslashEscapes(): self
    {
        return new self(
            'Phema cannot load while NO_BACKSLASH_ESCAPES is enabled: defaults and comments would be corrupted. '
            .'Disable that SQL mode and try again.'
        );
    }

    public static function currentSchema(): self
    {
        return new self('Phema cannot load on PostgreSQL because current_schema() is null.');
    }

    public static function forTable(string $table, string $driver, Throwable $previous): self
    {
        $message = "Phema could not load table [{$table}]: {$previous->getMessage()}";

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $message .= ' MySQL and MariaDB cannot roll back the tables already created. '
                .'phema:setup:fresh drops every table; use it to start over only if that is acceptable.';
        }

        if ($driver === 'pgsql' && str_contains($previous->getMessage(), 'max_locks_per_transaction')) {
            $message .= ' Increase PostgreSQL\'s max_locks_per_transaction and try again.';
        }

        return new self($message, 0, $previous);
    }

    public static function forMigrations(string $driver, Throwable $previous): self
    {
        $message = "Phema could not record the migration names: {$previous->getMessage()}";

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $message .= ' The table structure is already loaded and no partial name log was kept. '
                .'phema:setup:fresh drops every table; use it to start over only if that is acceptable.';
        }

        return new self($message, 0, $previous);
    }
}
