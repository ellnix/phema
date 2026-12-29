<?php

declare(strict_types=1);

namespace Phema\Translate;

use Illuminate\Database\Connection;
use Phema\Model\Column;
use Phema\Model\Problem;
use Phema\Model\Table;

/**
 * SQLite has forgotten string lengths, integer sizes and precisions. Each
 * declared type is written as one of the builder methods that create it, for
 * integers the widest.
 */
final readonly class SqliteTypes implements TypeMap
{
    public function __construct(
        private Connection $connection,
    ) {}

    public function column(Column $column, Table $table): array|Problem
    {
        $problem = fn (string $reason): Problem => new Problem('column', $table->name, $column->name, $reason);

        if ($column->comment !== null || $column->onUpdate !== null || $column->invisible || $column->srid !== null || $column->identity !== null) {
            return $problem('has an attribute that SQLite columns do not have');
        }

        $create = $column->enum === null ? $this->create($column, $table) : $this->enum($column);

        if (is_string($create)) {
            return $problem($create);
        }

        $chain = [$create];
        $increments = $create->method === 'bigIncrements';

        // A generated column is nullable unless told otherwise, any other the reverse.
        if ($column->generated !== null) {
            if (! $column->nullable) {
                $chain[] = new Call('nullable', [false]);
            }
        } elseif ($column->nullable && ! $increments) {
            $chain[] = new Call('nullable', []);
        }

        if ($column->default !== null) {
            $chain[] = $this->default($column, $create->method, $column->default);
        }

        if ($column->collation !== null) {
            $chain[] = new Call('collation', [$column->collation]);
        }

        if ($column->generated !== null) {
            $chain[] = new Call($column->stored ? 'storedAs' : 'virtualAs', [$column->generated]);
        }

        return $chain;
    }

    /**
     * @return Call|string The call, or why there is none.
     */
    private function create(Column $column, Table $table): Call|string
    {
        $call = fn (string $method, int ...$sizes): Call => new Call($method, [$column->name, ...array_values($sizes)]);
        $unsupported = "has the type \"{$column->type}\", which is not supported";

        return match ($column->type) {
            'integer' => $call($column->autoIncrement ? 'bigIncrements' : 'bigInteger'),
            // Declared as integer they store the same, except as a primary key, where integer means the rowid.
            'int', 'tinyint', 'smallint', 'mediumint', 'bigint' => $this->isPrimary($column, $table)
                ? "is a primary key of type \"{$column->type}\", which the schema builder can only create as integer"
                : $call('bigInteger'),
            'tinyint(1)' => $call('boolean'),
            'varchar' => $call('string', 255),
            'text' => $call('text'),
            'json' => $this->connection->getConfig('use_native_json') ? $call('json') : $unsupported,
            'jsonb' => $this->connection->getConfig('use_native_jsonb') ? $call('jsonb') : $unsupported,
            'float' => $call('float', 53),
            'double' => $call('double'),
            // SQLite has forgotten the precision. Elsewhere the file must neither round nor overflow
            // ordinary values, and 38 is the most that every engine accepts.
            'numeric' => $call('decimal', 38, 10),
            'datetime' => $call('dateTime', 0),
            'date' => $call('date'),
            'time' => $call('time', 0),
            'blob' => $call('binary'),
            'geometry' => $call('geometry'),
            default => $unsupported,
        };
    }

    private function enum(Column $column): Call|string
    {
        $values = $column->enum ?? [];

        if ($column->type !== 'varchar') {
            return 'has a check that enum() does not write for this type';
        }

        if (str_contains(implode('', $values), '\\')) {
            return 'has an enum value with a backslash, which Laravel cannot write';
        }

        if (str_contains($column->name, '"')) {
            return 'is an enum with a quote in its name, which Laravel does not escape inside the check';
        }

        // Laravel does not escape the values itself.
        return new Call('enum', [$column->name, array_map(fn (string $value): string => str_replace("'", "''", $value), $values)]);
    }

    private function default(Column $column, string $method, string $default): Call
    {
        if ($column->defaultIsExpression) {
            return $method === 'dateTime' && $default === 'CURRENT_TIMESTAMP'
                ? new Call('useCurrent', [])
                : new Call('default', [new Raw($default)]);
        }

        return new Call('default', [match (true) {
            $method === 'boolean' && in_array($default, ['0', '1'], true) => $default === '1',
            in_array($method, ['bigInteger', 'bigIncrements'], true) && (string) (int) $default === $default => (int) $default,
            default => $default,
        }]);
    }

    private function isPrimary(Column $column, Table $table): bool
    {
        foreach ($table->indexes as $index) {
            if ($index->kind === 'primary' && in_array($column->name, $index->columns, true)) {
                return true;
            }
        }

        return false;
    }
}
