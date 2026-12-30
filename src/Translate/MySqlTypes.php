<?php

declare(strict_types=1);

namespace Phema\Translate;

use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use LogicException;
use Phema\Model\Column;
use Phema\Model\Problem;
use Phema\Model\Table;

/**
 * The column types of MySQL and MariaDB that Blueprint creates again exactly.
 */
final readonly class MySqlTypes implements TypeMap
{
    /** @var array<string, array{string, string, string}> Signed, unsigned, and counting as the whole key. */
    private const array INTEGERS = [
        'tinyint' => ['tinyInteger', 'unsignedTinyInteger', 'tinyIncrements'],
        'smallint' => ['smallInteger', 'unsignedSmallInteger', 'smallIncrements'],
        'mediumint' => ['mediumInteger', 'unsignedMediumInteger', 'mediumIncrements'],
        'int' => ['integer', 'unsignedInteger', 'increments'],
        'bigint' => ['bigInteger', 'unsignedBigInteger', 'bigIncrements'],
    ];

    /** @var array<string, string> Types that take no argument. */
    private const array PLAIN = [
        'tinytext' => 'tinyText',
        'text' => 'text',
        'mediumtext' => 'mediumText',
        'longtext' => 'longText',
        'blob' => 'binary',
        'double' => 'double',
        'date' => 'date',
        'json' => 'json',
    ];

    /** @var array<string, ?string> Reported type to geometry() subtype. */
    private const array SPATIAL = [
        'geometry' => null,
        'point' => 'point',
        'linestring' => 'linestring',
        'polygon' => 'polygon',
        'geometrycollection' => 'geometrycollection',
        // MySQL 8 shortens it.
        'geomcollection' => 'geometrycollection',
        'multipoint' => 'multipoint',
        'multilinestring' => 'multilinestring',
        'multipolygon' => 'multipolygon',
    ];

    private bool $maria;

    /** What uuid() creates follows the driver's grammar, not only the server. */
    private bool $uuidIsNative;

    public function __construct(Connection $connection)
    {
        if (! $connection instanceof MySqlConnection) {
            throw new LogicException('MySqlTypes needs a MySQL or MariaDB connection.');
        }

        $this->maria = $connection->isMaria();
        $this->uuidIsNative = $this->maria && $connection->getDriverName() === 'mariadb'
            && version_compare($connection->getServerVersion(), '10.7', '>=');
    }

    public function column(Column $column, Table $table): array|Problem
    {
        $problem = fn (string $reason): Problem => new Problem('column', $table->name, $column->name, $reason);

        if (preg_match('/^([a-z0-9]+)(?:\((.*)\))?( unsigned)?$/s', $column->type, $match) !== 1) {
            return $problem("has the type [{$column->type}], which the schema builder cannot express");
        }

        $base = $match[1];
        $arguments = $match[2] ?? '';
        $unsigned = isset($match[3]);
        $integer = isset(self::INTEGERS[$base]);
        $increments = false;

        if ($column->autoIncrement) {
            $key = $this->primaryKey($table);

            if (! $integer) {
                return $problem('counts up but is not an integer');
            }

            if (! in_array($column->name, $key, true)) {
                return $problem('counts up outside the primary key, so Laravel would add a key of its own');
            }

            if ($key[0] !== $column->name) {
                return $problem('counts up but does not come first in its primary key');
            }

            $increments = $unsigned && count($key) === 1;
        }

        $create = match (true) {
            $increments => new Call(self::INTEGERS[$base][2], [$column->name]),
            // tinyint(1) is how boolean() is spelled; every other display width is only display.
            $base === 'tinyint' && $arguments === '1' && ! $column->autoIncrement => new Call('boolean', [$column->name]),
            $integer => new Call(self::INTEGERS[$base][$unsigned ? 1 : 0], [$column->name]),
            default => $this->create($column, $base, $arguments),
        };

        if ($create === null) {
            return $problem("has the type [{$column->type}], which the schema builder cannot express");
        }

        if (is_string($create)) {
            return $problem($create);
        }

        $calls = [$create];

        // The increments methods carry both of these.
        if ($unsigned && (! $integer || $create->method === 'boolean')) {
            $calls[] = new Call('unsigned', []);
        }

        if ($column->autoIncrement && ! $increments) {
            $calls[] = new Call('autoIncrement', []);
        }

        if ($column->generated !== null) {
            $calls[] = new Call($column->stored ? 'storedAs' : 'virtualAs', [$column->generated]);

            // Laravel writes no "not null" for a generated column unless told.
            if (! $column->nullable) {
                $calls[] = new Call('nullable', [false]);
            }
        } else {
            if ($column->default !== null) {
                if (in_array($base, ['binary', 'varbinary', 'blob'], true) && ! $column->defaultIsExpression) {
                    return $problem('has a binary default, which the server does not report exactly');
                }

                $calls[] = $this->defaultCall($column->default, $column->defaultIsExpression, $create->method, $base, (int) $arguments);
            }

            if ($column->nullable) {
                $calls[] = new Call('nullable', []);
            }
        }

        if ($column->onUpdate !== null) {
            // Every other type would drop it without a word.
            if (! in_array($base, ['datetime', 'timestamp'], true)) {
                return $problem('has ON UPDATE on a type for which the schema builder cannot set it');
            }

            $calls[] = new Call('useCurrentOnUpdate', []);
        }

        if ($column->collation !== null) {
            $calls[] = new Call('collation', [$column->collation]);
        }

        if ($column->comment !== null) {
            $calls[] = new Call('comment', [$column->comment]);
        }

        if ($column->invisible) {
            $calls[] = new Call('invisible', []);
        }

        return $calls;
    }

    /**
     * The creating call of a type that is not an integer.
     *
     * @return Call|string|null A reason, or null for a type without an exact method.
     */
    private function create(Column $column, string $base, string $arguments): Call|string|null
    {
        $name = $column->name;
        $number = ctype_digit($arguments) ? (int) $arguments : null;

        if (isset(self::PLAIN[$base])) {
            return $arguments === '' ? new Call(self::PLAIN[$base], [$name]) : null;
        }

        if (array_key_exists($base, self::SPATIAL)) {
            // geometry() writes no SRID for 0, and MySQL tells that from none.
            return $column->srid === 0
                ? 'has the SRID 0, which the schema builder cannot set'
                : new Call('geometry', [$name, self::SPATIAL[$base], $column->srid ?? 0]);
        }

        return match ($base) {
            'char' => $number === 36 && ! $this->uuidIsNative
                ? new Call('uuid', [$name])
                : ($number === null ? null : new Call('char', [$name, $number])),
            // Laravel reads a length of 0 as none.
            'varchar' => $number === null || $number === 0 ? null : new Call('string', [$name, $number]),
            'binary', 'varbinary' => $number === null || $number === 0 ? null : new Call('binary', [$name, $number, $base === 'binary']),
            'decimal' => preg_match('/^(\d+),(\d+)$/', $arguments, $match) === 1
                ? new Call('decimal', [$name, (int) $match[1], (int) $match[2]])
                : null,
            // "float(8,2)" rounds differently; without a precision Laravel writes plain "float".
            'float' => $arguments === '' ? new Call('float', [$name, 0]) : null,
            'datetime' => new Call('dateTime', [$name, $number ?? 0]),
            'time', 'timestamp' => new Call($base, [$name, $number ?? 0]),
            'year' => $arguments === '' || $arguments === '4' ? new Call('year', [$name]) : null,
            'enum', 'set' => $this->enum($base, $name, $column->enum ?? []),
            'vector' => $this->maria && $number !== null ? new Call('vector', [$name, $number]) : null,
            'uuid' => $this->uuidIsNative
                ? new Call('uuid', [$name])
                : 'is a MariaDB UUID, which only the mariadb driver can create',
            default => null,
        };
    }

    /**
     * Laravel writes the values between quotes without escaping them.
     *
     * @param  list<string>  $values
     */
    private function enum(string $method, string $name, array $values): Call|string
    {
        foreach ($values as $value) {
            if (str_contains($value, '\\')) {
                return 'has a value with a backslash, which Laravel does not escape';
            }
        }

        return new Call($method, [$name, array_map(fn (string $value): string => str_replace("'", "''", $value), $values)]);
    }

    private function defaultCall(string $default, bool $expression, string $method, string $base, int $precision): Call
    {
        if ($expression) {
            // The legacy form, without parentheses; "(now())" is reported as "now()" and stays one.
            // useCurrent() takes the column's precision, which a MariaDB default may differ from.
            if (in_array($base, ['datetime', 'timestamp'], true) && preg_match('/^current_timestamp(?:\((\d*)\))?$/i', $default, $match) === 1
                && (int) ($match[1] ?? 0) === $precision) {
                return new Call('useCurrent', []);
            }

            // MySQL takes an expression only in parentheses and reports it without them.
            return new Call('default', [new Raw($this->maria ? $default : "({$default})")]);
        }

        if ($method === 'boolean' && ($default === '0' || $default === '1')) {
            return new Call('default', [$default === '1']);
        }

        $integer = isset(self::INTEGERS[$base]) && (string) (int) $default === $default;

        return new Call('default', [$integer ? (int) $default : $default]);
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
