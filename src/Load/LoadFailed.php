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
            $message .= ' MySQL and MariaDB cannot roll back the tables already created; use phema:setup:fresh to start over.';
        }

        if ($driver === 'pgsql' && str_contains($previous->getMessage(), 'max_locks_per_transaction')) {
            $message .= ' Increase PostgreSQL\'s max_locks_per_transaction and try again.';
        }

        return new self($message, 0, $previous);
    }
}
