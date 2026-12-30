<?php

declare(strict_types=1);

namespace Phema\Load;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\ForeignKeyDefinition;

final readonly class PendingKey
{
    public function __construct(
        public Connection $connection,
        public string $table,
        public ForeignKeyDefinition $definition,
        /** Made by the table's create statement, which no server checks in full. */
        public bool $inline,
    ) {}

    public function name(): string
    {
        $name = $this->definition->get('index');

        return is_string($name) ? $name : '';
    }
}
