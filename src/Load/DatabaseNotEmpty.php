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
        $count = count($tables);
        $noun = $count === 1 ? 'table' : 'tables';
        $names = implode(', ', array_slice($tables, 0, 3));

        if ($count > 3) {
            $names .= ', ...';
        }

        parent::__construct(
            "Phema will not load into a database that already contains {$count} {$noun} [{$names}]. "
            .'Use --force to override this guard.'
        );
    }
}
