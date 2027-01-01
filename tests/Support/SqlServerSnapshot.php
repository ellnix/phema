<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Database\Connection;

/**
 * What the catalog of a SQL Server database says, read without our reader.
 */
final class SqlServerSnapshot
{
    /**
     * Names the file does not carry are left out: those of primary keys, checks
     * and default constraints.
     *
     * @return array<string, array<string, array<int, array<array-key, ?string>>>> By table, then kind.
     */
    public static function of(Connection $connection): array
    {
        // The loader records migrations in a table of its own, which is not part of the structure.
        $migrations = "N'".str_replace("'", "''", $connection->getTablePrefix())."migrations'";
        $queries = [
            'table' => "select t.name as of_table, t.uses_ansi_nulls, t.temporal_type, t.is_memory_optimized
                from sys.tables t where t.schema_id = schema_id() and t.name <> {$migrations} order by t.name",
            'columns' => "select t.name as of_table, c.name, y.name as type, c.max_length, c.precision, c.scale, c.is_nullable, c.collation_name,
                    c.is_identity, cast(i.seed_value as nvarchar(40)) as seed, cast(i.increment_value as nvarchar(40)) as step,
                    m.definition as computed, m.is_persisted, d.definition as [default]
                from sys.tables t
                join sys.columns c on c.object_id = t.object_id
                join sys.types y on y.user_type_id = c.user_type_id
                left join sys.identity_columns i on i.object_id = c.object_id and i.column_id = c.column_id
                left join sys.computed_columns m on m.object_id = c.object_id and m.column_id = c.column_id
                left join sys.default_constraints d on d.object_id = c.default_object_id
                where t.schema_id = schema_id() and t.name <> {$migrations}
                order by t.name, c.column_id",
            'checks' => "select t.name as of_table, c.name as [column], k.definition, k.is_disabled, k.is_not_trusted
                from sys.tables t
                join sys.check_constraints k on k.parent_object_id = t.object_id
                left join sys.columns c on c.object_id = t.object_id and c.column_id = k.parent_column_id
                where t.schema_id = schema_id() and t.name <> {$migrations}
                order by t.name, c.name, k.definition",
            'indexes' => "select t.name as of_table, case when i.is_primary_key = 1 then 'primary' else i.name end as name, i.type_desc,
                    i.is_unique, i.is_unique_constraint, i.is_primary_key, i.is_disabled, i.fill_factor, i.has_filter,
                    c.name as [column], x.key_ordinal, x.is_descending_key, x.is_included_column
                from sys.tables t
                join sys.indexes i on i.object_id = t.object_id and i.index_id > 0
                join sys.index_columns x on x.object_id = i.object_id and x.index_id = i.index_id
                join sys.columns c on c.object_id = x.object_id and c.column_id = x.column_id
                where t.schema_id = schema_id() and t.name <> {$migrations}
                order by t.name, case when i.is_primary_key = 1 then 'primary' else i.name end, x.key_ordinal",
            'foreignKeys' => "select t.name as of_table, k.name, c.name as [column], r.name as target, f.name as target_column,
                    k.delete_referential_action_desc, k.update_referential_action_desc, k.is_disabled, k.is_not_trusted
                from sys.tables t
                join sys.foreign_keys k on k.parent_object_id = t.object_id
                join sys.foreign_key_columns p on p.constraint_object_id = k.object_id
                join sys.columns c on c.object_id = p.parent_object_id and c.column_id = p.parent_column_id
                join sys.tables r on r.object_id = k.referenced_object_id
                join sys.columns f on f.object_id = p.referenced_object_id and f.column_id = p.referenced_column_id
                where t.schema_id = schema_id() and t.name <> {$migrations}
                order by t.name, k.name, p.constraint_column_id",
        ];
        $snapshot = [];

        foreach ($queries as $kind => $query) {
            foreach ($connection->select($query) as $row) {
                $values = array_map(fn (mixed $value): ?string => $value === null ? null : (is_scalar($value) ? (string) $value : ''), (array) $row);
                $table = (string) $values['of_table'];
                unset($values['of_table']);
                $snapshot[$table][$kind][] = $values;
            }
        }

        return $snapshot;
    }

    /**
     * What a load of the source must look like: the accepted differences of the
     * design, and no others.
     *
     * @param  array<string, array<string, array<int, array<array-key, ?string>>>>  $snapshot
     * @return array<string, array<string, array<int, array<array-key, ?string>>>>
     */
    public static function expected(array $snapshot): array
    {
        foreach ($snapshot as $table => $parts) {
            foreach ($parts['columns'] ?? [] as $at => $column) {
                // "numeric" becomes "decimal".
                if ($column['type'] === 'numeric') {
                    $column['type'] = 'decimal';
                }

                $column['default'] = self::literal($column['default'], (string) $column['type']);
                $snapshot[$table]['columns'][$at] = $column;
            }

            // A unique constraint becomes a unique index.
            foreach ($parts['indexes'] ?? [] as $at => $index) {
                $snapshot[$table]['indexes'][$at]['is_unique_constraint'] = '0';
            }

            // A key or an enum added "with nocheck" is written like any other.
            foreach (['checks', 'foreignKeys'] as $kind) {
                foreach ($parts[$kind] ?? [] as $at => $constraint) {
                    $snapshot[$table][$kind][$at]['is_not_trusted'] = '0';
                }
            }
        }

        return $snapshot;
    }

    /**
     * The form Laravel gives a literal: quoted, and N only where it needs one.
     * A default of NULL is left out.
     */
    private static function literal(?string $default, string $type): ?string
    {
        if ($default === null || $default === '(NULL)') {
            return null;
        }

        if (preg_match('/^\(N\'((?:[\x00-\x26\x28-\x7F]|\'\')*)\'\)$/D', $default, $match) === 1) {
            return "('{$match[1]}')";
        }

        $numeric = in_array($type, ['bigint', 'int', 'smallint', 'tinyint', 'bit', 'decimal', 'float', 'real'], true);

        // A fraction on an integer column is not a literal the builder could write.
        $pattern = in_array($type, ['decimal', 'float', 'real'], true) ? '/^\(\((-?\d+(?:\.\d*)?)\)\)$/' : '/^\(\((-?\d+)\.?\)\)$/';

        return $numeric && preg_match($pattern, $default, $match) === 1 ? "('".rtrim($match[1], '.')."')" : $default;
    }
}
