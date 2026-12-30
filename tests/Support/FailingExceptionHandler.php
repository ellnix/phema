<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Contracts\Debug\ExceptionHandler;
use RuntimeException;
use Throwable;

/**
 * An application whose logging is broken.
 */
final class FailingExceptionHandler implements ExceptionHandler
{
    public int $reported = 0;

    public function report(Throwable $e): void
    {
        $this->reported++;

        throw new RuntimeException('no log either');
    }

    public function shouldReport(Throwable $e): bool
    {
        return true;
    }

    public function render($request, Throwable $e): never
    {
        throw $e;
    }

    public function renderForConsole($output, Throwable $e): void {}
}
