<?php

declare(strict_types=1);

namespace Phema\Model;

/**
 * What was read from one database, before anything is translated or ignored.
 *
 * In the whole model, table names (including foreign key targets) have the
 * connection prefix removed. Index and constraint names are kept verbatim,
 * because Laravel uses an explicit name as it is.
 */
final readonly class Database
{
    /**
     * @param  list<Table>  $tables  Never the migrations table.
     * @param  list<string>  $migrations  In the order they were run.
     * @param  list<Problem>  $problems  Everything present that the model cannot hold.
     */
    public function __construct(
        public array $tables,
        public array $migrations,
        public array $problems,
    ) {}
}
