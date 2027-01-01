<?php

declare(strict_types=1);

namespace Phema\Translate;

use Phema\Model\Column;
use Phema\Model\Problem;
use Phema\Model\Table;
use Phema\SqlText;

/**
 * SQL Server's types, as Laravel reports them from lengths in characters and,
 * for times, the scale.
 */
final class SqlServerTypes implements TypeMap
{
    /** Types without arguments. */
    private const array PLAIN = [
        'bigint' => 'bigInteger',
        'int' => 'integer',
        'smallint' => 'smallInteger',
        // 0 to 255, so the signed tinyInteger() of other engines would not hold it.
        'tinyint' => 'unsignedTinyInteger',
        'bit' => 'boolean',
        // text() is the same here, and holds 64 KB on MySQL.
        'nvarchar(max)' => 'longText',
        'uniqueidentifier' => 'uuid',
        'date' => 'date',
        'geometry' => 'geometry',
        'geography' => 'geography',
    ];

    private const array INCREMENTS = [
        'bigInteger' => 'bigIncrements',
        'integer' => 'increments',
        'smallInteger' => 'smallIncrements',
        'unsignedTinyInteger' => 'tinyIncrements',
    ];

    /** Laravel creates only the Unicode types. */
    private const array NOT_UNICODE = [
        'varchar' => 'is varchar, and the schema builder creates only nvarchar',
        'char' => 'is char, and the schema builder creates only nchar',
    ];

    /** What useCurrent() is stored as, by the types it is written for. */
    private const array CURRENT = [
        '(getdate())' => '/^(datetime|datetime2\(\d\)|datetimeoffset\(\d\))$/',
        '(CONVERT([date],getdate()))' => '/^date$/',
    ];

    public function column(Column $column, Table $table): array|Problem
    {
        $problem = fn (string $reason): Problem => new Problem('column', $table->name, $column->name, $reason);

        // identity is PostgreSQL's; SQL Server's counts as auto-increment.
        if ($column->identity !== null || $column->onUpdate !== null || $column->invisible || $column->srid !== null || $column->comment !== null) {
            return $problem('has an attribute that SQL Server columns cannot be given');
        }

        if ($column->generated !== null) {
            return $this->computed($column, $column->generated, $problem);
        }

        if (preg_match('/^(varchar|char)\(/', $column->type, $match) === 1) {
            return $problem(self::NOT_UNICODE[$match[1]]);
        }

        if ($column->enum !== null) {
            $refused = match (true) {
                // Laravel writes the collation after the check, which is a syntax error.
                $column->collation !== null => 'is an enum with a collation of its own, which the schema builder cannot write',
                str_contains($column->name, '"') => 'is an enum whose name has a double quote, which Laravel cannot write',
                default => null,
            };

            if ($refused !== null) {
                return $problem($refused);
            }
        }

        $create = $column->enum === null ? $this->create($column) : $this->enum($column, $column->enum);

        if ($create === null) {
            return $problem("has the type {$column->type}, which the schema builder cannot express");
        }

        $after = [];

        if ($column->autoIncrement) {
            $increments = self::INCREMENTS[$create->method] ?? null;
            $primary = $this->primaryKey($table);

            if ($increments === null || $column->nullable || $column->default !== null) {
                return $problem('counts up in a way the schema builder cannot express');
            }

            if (! in_array($column->name, $primary, true)) {
                return $problem('counts up outside the primary key');
            }

            if ($primary === [$column->name]) {
                $create = new Call($increments, $create->arguments);
            } else {
                $after[] = new Call('autoIncrement', []);
            }
        }

        $chain = [$create];

        if ($column->nullable) {
            $chain[] = new Call('nullable', []);
        }

        if ($column->default !== null) {
            if (! $column->defaultIsExpression && ! SqlText::quotes(str_replace("'", "''", $column->default), 'sqlsrv')) {
                return $problem('has a default that Laravel cannot write');
            }

            $chain[] = $this->default($column->default, $column);
        }

        if ($column->collation !== null) {
            $chain[] = new Call('collation', [$column->collation]);
        }

        return [...$chain, ...$after];
    }

    /**
     * computed() takes its expression as a string, which the translator does
     * not look at, so what the loader would refuse is refused here.
     *
     * @param  callable(string): Problem  $problem
     * @return list<Call>|Problem
     */
    private function computed(Column $column, string $expression, callable $problem): array|Problem
    {
        $refusal = SqlText::refusal($expression, 'sqlsrv');

        if ($refusal !== null) {
            return $problem("has an expression that {$refusal}");
        }

        // Nullability and collation follow from the expression.
        $chain = [new Call('computed', [$column->name, $expression])];

        return $column->stored ? [...$chain, new Call('persisted', [])] : $chain;
    }

    private function create(Column $column): ?Call
    {
        $type = $column->type;
        $call = fn (string $method, int|bool ...$arguments): Call => new Call($method, [$column->name, ...array_values($arguments)]);

        if (isset(self::PLAIN[$type])) {
            return $call(self::PLAIN[$type]);
        }

        // float(24) and below is what "real" is.
        if ($type === 'real' || $type === 'float(53)') {
            return $call('float', $type === 'real' ? 24 : 53);
        }

        if (preg_match('/^(?:decimal|numeric)\((\d+),(\d+)\)$/', $type, $match) === 1) {
            return $call('decimal', (int) $match[1], (int) $match[2]);
        }

        if (preg_match('/^(nvarchar|nchar)\((\d+)\)$/', $type, $match) === 1) {
            return $call($match[1] === 'nchar' ? 'char' : 'string', (int) $match[2]);
        }

        if ($type === 'datetime') {
            return $call('dateTime', 0);
        }

        // Laravel's precision 0 is "datetime", or no precision, which is 7. Its 0 for
        // datetime2, datetimeoffset and time is therefore out of reach.
        if (preg_match('/^(datetime2|datetimeoffset|time)\(([1-7])\)$/', $type, $match) === 1) {
            $precision = (int) $match[2];

            return match ($match[1]) {
                'datetime2' => $call('dateTime', $precision),
                'datetimeoffset' => $call('dateTimeTz', $precision === 7 ? 0 : $precision),
                'time' => $call('time', $precision === 7 ? 0 : $precision),
            };
        }

        if ($type === 'varbinary(max)') {
            return $call('binary');
        }

        if (preg_match('/^(varbinary|binary)\((\d+)\)$/', $type, $match) === 1) {
            return $match[1] === 'binary' ? $call('binary', (int) $match[2], true) : $call('binary', (int) $match[2]);
        }

        return null;
    }

    /**
     * Only the values of the check that enum() writes end up here. Laravel puts
     * them between quotes as they are, so they are doubled here.
     *
     * @param  list<string>  $values
     */
    private function enum(Column $column, array $values): ?Call
    {
        if ($column->type !== 'nvarchar(255)') {
            return null;
        }

        return new Call('enum', [$column->name, array_map(fn (string $value): string => str_replace("'", "''", $value), $values)]);
    }

    /**
     * A literal becomes an int or a bool only where the file should show one.
     */
    private function default(string $value, Column $column): Call
    {
        if ($column->defaultIsExpression) {
            return isset(self::CURRENT[$value]) && preg_match(self::CURRENT[$value], $column->type) === 1
                ? new Call('useCurrent', [])
                : new Call('default', [new Raw($value)]);
        }

        return new Call('default', [match (true) {
            $column->type === 'bit' && ($value === '0' || $value === '1') => $value === '1',
            in_array($column->type, ['tinyint', 'smallint', 'int', 'bigint'], true) && (string) (int) $value === $value => (int) $value,
            default => $value,
        }]);
    }

    /**
     * @return list<string>
     */
    private function primaryKey(Table $table): array
    {
        foreach ($table->indexes as $index) {
            if ($index->kind === 'primary') {
                return $index->columns;
            }
        }

        return [];
    }
}
