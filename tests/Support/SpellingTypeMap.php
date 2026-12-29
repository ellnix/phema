<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Phema\Model\Column;
use Phema\Model\Problem;
use Phema\Model\Table;
use Phema\Translate\Call;
use Phema\Translate\TypeMap;

/**
 * Spells a column out: its type is the method that creates it (the type
 * "problem" has none), and every other property appears in the chain.
 */
final class SpellingTypeMap implements TypeMap
{
    /** @var array<string, Table> The table each column was asked about, by "table.column". */
    public array $asked = [];

    public function column(Column $column, Table $table): array|Problem
    {
        $this->asked["{$table->name}.{$column->name}"] = $table;

        if ($column->type === 'problem') {
            return new Problem('column', $table->name, $column->name, 'has a type without a method');
        }

        $chain = [new Call($column->type, [$column->name])];

        if ($column->autoIncrement && ! str_ends_with(strtolower($column->type), 'increments')) {
            $chain[] = new Call('autoIncrement', []);
        }

        $chain[] = new Call('facts', [
            $column->nullable, $column->default, $column->defaultIsExpression, $column->autoIncrement,
            $column->identity, $column->collation, $column->comment, $column->generated, $column->stored,
            $column->onUpdate, $column->invisible, $column->srid, $column->enum,
        ]);

        return $chain;
    }
}
