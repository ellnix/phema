<?php

declare(strict_types=1);

namespace Phema\Translate;

use Phema\Model\Column;
use Phema\Model\Problem;
use Phema\Model\Table;

/**
 * PostgreSQL's types, as format_type() spells them.
 */
final class PostgresTypes implements TypeMap
{
    /** Types without arguments. */
    private const array PLAIN = [
        'smallint' => 'smallInteger',
        'integer' => 'integer',
        'bigint' => 'bigInteger',
        'boolean' => 'boolean',
        'text' => 'text',
        // Without a length it stores what text does.
        'character varying' => 'text',
        'date' => 'date',
        'json' => 'json',
        'jsonb' => 'jsonb',
        'bytea' => 'binary',
        'uuid' => 'uuid',
        'inet' => 'ipAddress',
        'macaddr' => 'macAddress',
        'tsvector' => 'tsvector',
    ];

    private const array INCREMENTS = [
        'smallInteger' => 'smallIncrements',
        'integer' => 'increments',
        'bigInteger' => 'bigIncrements',
    ];

    /** PostGIS and pgvector may live in a schema of their own, which then precedes the type's name. */
    private const string EXTENSION_SCHEMA = '(?:(?:[a-z_][a-z0-9_]*|"(?:[^"]|"")+")\.)?';

    public function column(Column $column, Table $table): array|Problem
    {
        $problem = fn (string $reason): Problem => new Problem('column', $table->name, $column->name, $reason);

        if ($column->onUpdate !== null || $column->invisible || $column->srid !== null) {
            return $problem('has an attribute that PostgreSQL columns cannot be given');
        }

        foreach ([$column->generated, $column->defaultIsExpression ? $column->default : null] as $sql) {
            if ($sql !== null && $this->hasPlaceholder($sql)) {
                return $problem('has an expression with a "?" operator, which PDO takes for a parameter');
            }
        }

        $create = $column->enum === null ? $this->create($column) : $this->enum($column, $column->enum);

        if ($create === null) {
            return $problem("has the type {$column->type}, which the schema builder cannot express");
        }

        $counting = $column->autoIncrement || $column->identity !== null;
        $after = [];

        if ($counting) {
            $increments = self::INCREMENTS[$create->method] ?? null;
            $primary = $this->primaryKey($table);
            $keyed = in_array($column->name, $primary, true);

            if ($increments === null || $column->nullable || $column->default !== null || $column->generated !== null) {
                return $problem('counts up in a way the schema builder cannot express');
            }

            if ($column->autoIncrement && ! $keyed) {
                return $problem('counts up outside the primary key');
            }

            if ($primary === [$column->name]) {
                $create = new Call($increments, $create->arguments);
            } elseif ($keyed) {
                $after[] = new Call('autoIncrement', []);
            }
        }

        $chain = [$create];

        if ($column->nullable) {
            $chain[] = new Call('nullable', []);
        }

        if ($column->default !== null) {
            $chain[] = new Call('default', [$this->default($column->default, $column)]);
        }

        if ($column->collation !== null) {
            $chain[] = new Call('collation', [$column->collation]);
        }

        if ($column->comment !== null) {
            $chain[] = new Call('comment', [$column->comment]);
        }

        if ($column->generated !== null) {
            $chain[] = new Call($column->stored ? 'storedAs' : 'virtualAs', [$column->generated]);
        }

        if ($column->identity !== null) {
            $chain[] = new Call('generatedAs', []);

            if ($column->identity === 'always') {
                $chain[] = new Call('always', []);
            }
        }

        return [...$chain, ...$after];
    }

    private function create(Column $column): ?Call
    {
        $name = $column->name;
        $type = $column->type;
        $call = fn (string $method, mixed ...$arguments): Call => new Call($method, [$name, ...array_values(array_filter($arguments, fn (mixed $argument): bool => is_scalar($argument)))]);

        if (isset(self::PLAIN[$type])) {
            return $call(self::PLAIN[$type]);
        }

        // float(24) is what "real" is, and float(53) "double precision".
        if ($type === 'real' || $type === 'double precision') {
            return $call('float', $type === 'real' ? 24 : 53);
        }

        if (preg_match('/^numeric\((\d+),(-?\d+)\)$/', $type, $match) === 1) {
            return $call('decimal', (int) $match[1], (int) $match[2]);
        }

        if (preg_match('/^(character|character varying)\((\d+)\)$/', $type, $match) === 1) {
            return $call($match[1] === 'character' ? 'char' : 'string', (int) $match[2]);
        }

        // Without a precision PostgreSQL keeps six digits, and Laravel would keep none.
        if (preg_match('/^(timestamp|time)(?:\((\d)\))? (with|without) time zone$/', $type, $match) === 1) {
            $method = $match[1] === 'timestamp' ? 'dateTime' : 'time';

            return $call($match[3] === 'with' ? "{$method}Tz" : $method, $match[2] === '' ? 6 : (int) $match[2]);
        }

        $schema = self::EXTENSION_SCHEMA;

        if (preg_match("/^{$schema}vector(?:\\((\\d+)\\))?$/", $type, $match) === 1) {
            return $call('vector', isset($match[1]) ? (int) $match[1] : null);
        }

        if (preg_match("/^{$schema}(geometry|geography)(?:\\(([A-Za-z]+)(?:,(\\d+))?\\))?$/", $type, $match) === 1) {
            $subtype = isset($match[2]) ? strtolower($match[2]) : null;

            return $call($match[1], $subtype, isset($match[3]) ? (int) $match[3] : null);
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
        if ($column->type !== 'character varying(255)' || str_contains(implode('', $values), '\\')) {
            return null;
        }

        return new Call('enum', [$column->name, array_map(fn (string $value): string => str_replace("'", "''", $value), $values)]);
    }

    /**
     * A literal becomes an int or a bool only where the file should show one.
     */
    private function default(string $value, Column $column): Raw|bool|int|string
    {
        if ($column->defaultIsExpression) {
            return new Raw($value);
        }

        if ($column->type === 'boolean' && ($value === 'true' || $value === 'false')) {
            return $value === 'true';
        }

        if (in_array($column->type, ['smallint', 'integer', 'bigint'], true) && (string) (int) $value === $value) {
            return (int) $value;
        }

        return $value;
    }

    /**
     * A "?" outside string literals and quoted names.
     */
    private function hasPlaceholder(string $sql): bool
    {
        $bare = preg_replace('/\'(?:[^\']++|\'\')*+\'|"(?:[^"]++|"")*+"/', '', $sql);

        // Where the pattern gives up, nothing is known about the expression.
        return $bare === null || str_contains($bare, '?');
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
