<?php

declare(strict_types=1);

namespace Phema;

use Closure;
use Throwable;

/**
 * Some Laravel 12 releases do not put their state back when the closure given
 * to Connection::pretend() or Migrator::usingConnection() throws: a connection
 * then goes on sending nothing, or stays the default one. So the closure does
 * not throw through them.
 *
 * @internal
 */
final class LaravelCleanup
{
    /**
     * @param  Closure(Closure(): mixed): mixed  $method  Calls the Laravel method with the closure.
     * @param  Closure(): mixed  $work
     */
    public static function around(Closure $method, Closure $work): void
    {
        $failure = null;

        $method(static function () use ($work, &$failure): mixed {
            try {
                return $work();
            } catch (Throwable $error) {
                $failure = $error;

                return null;
            }
        });

        if ($failure !== null) {
            throw $failure;
        }
    }
}
