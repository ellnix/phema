<?php

declare(strict_types=1);

namespace Phema\Load;

use RuntimeException;

final class DatabaseNotEmpty extends RuntimeException
{
    /**
     * @param  list<string>  $tables
     */
    public function __construct(array $tables)
    {
        $names = implode(', ', $tables);

        parent::__construct("Phema will not load into a database that already contains tables [{$names}]. Use --force to override this guard.");
    }
}
