<?php

declare(strict_types=1);

namespace Phema\Load;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\ForeignKeyDefinition;

final class PendingKey
{
    /** Made by the table's create statement, which no server checks in full. */
    public bool $inline = false;

    public function __construct(
        public readonly Connection $connection,
        public readonly string $table,
        public readonly ForeignKeyDefinition $definition,
    ) {}

    public function name(): string
    {
        $name = $this->definition->get('index');

        return is_string($name) ? $name : '';
    }

    public function target(): string
    {
        $table = $this->definition->get('on');

        return is_string($table) ? $table : '';
    }

    /**
     * @return list<string>
     */
    public function columns(): array
    {
        return $this->strings($this->definition->get('columns'));
    }

    /**
     * @return list<string>
     */
    public function references(): array
    {
        return $this->strings($this->definition->get('references'));
    }

    /**
     * @return list<string>
     */
    private function strings(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : [$value], is_string(...)));
    }
}
