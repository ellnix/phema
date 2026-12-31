<?php

declare(strict_types=1);

namespace Phema\Load;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\ForeignKeyDefinition;

final class PendingKey
{
    public function __construct(
        public readonly Connection $connection,
        public readonly string $table,
        public readonly ForeignKeyDefinition $definition,
        /** Made by the table's create statement, which no server checks in full. */
        public bool $inline,
    ) {}

    public function target(): string
    {
        $table = $this->definition->get('on');

        return is_string($table) ? $table : '';
    }

    public function name(): string
    {
        $name = $this->definition->get('index');

        return is_string($name) ? $name : '';
    }
}
