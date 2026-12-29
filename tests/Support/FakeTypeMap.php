<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Database\Connection;
use Phema\Model\Column;
use Phema\Model\Table;
use Phema\Translate\Call;
use Phema\Translate\TypeMap;

/**
 * Writes every column as a string, and remembers the connection it was made for.
 */
final class FakeTypeMap implements TypeMap
{
    public function __construct(
        public readonly Connection $connection,
    ) {}

    public function column(Column $column, Table $table): array
    {
        return [new Call('string', [$column->name])];
    }
}
