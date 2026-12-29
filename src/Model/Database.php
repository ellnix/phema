<?php

declare(strict_types=1);

namespace Phema\Model;

/**
 * What was read from one database, before anything is translated or ignored.
 *
 * In the whole model, table names (including foreign key targets) have the
 * connection prefix removed. Index and constraint names are kept verbatim,
 * because Laravel uses an explicit name as it is.
 *
 * The reader also reports each table in another schema of the search path as a
 * problem of kind "table" named "schema.table", and drops the inspector's
 * problems about the migrations table, which the inspector cannot recognise.
 */
final readonly class Database
{
    /**
     * @param  list<Table>  $tables  Never the migrations table.
     * @param  list<string>  $migrations  In no order that means anything; the translator sorts them by name.
     * @param  list<Problem>  $problems  Everything present that the model cannot hold.
     * @param  int  $unprefixedTables  Tables skipped for not carrying the connection prefix.
     */
    public function __construct(
        public array $tables,
        public array $migrations,
        public array $problems,
        public int $unprefixedTables,
    ) {}
}
