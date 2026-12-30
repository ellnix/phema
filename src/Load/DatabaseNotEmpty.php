<?php

declare(strict_types=1);

namespace Phema\Load;

use RuntimeException;

final class DatabaseNotEmpty extends RuntimeException
{
    /**
     * @param  list<string>  $tables
     * @param  string  $option  What skips the guard in the command that was run.
     */
    public function __construct(array $tables, string $option = '--force')
    {
        $count = count($tables);
        $noun = $count === 1 ? 'table' : 'tables';
        $names = implode(', ', array_slice($tables, 0, 3));

        if ($count > 3) {
            $names .= ', ...';
        }

        parent::__construct(
            "Phema will not load into a database that already contains {$count} {$noun} [{$names}]. "
            ."Use {$option} to override this guard."
        );
    }
}
