<?php

declare(strict_types=1);

namespace Phema\Translate;

use Illuminate\Database\Schema\Blueprint;
use Phema\Model\Column;
use Phema\Model\Database;
use Phema\Model\ForeignKey;
use Phema\Model\Index;
use Phema\Model\Problem;
use Phema\Model\Table;
use Phema\SqlText;

/**
 * Turns the model into builder calls. Whatever the file cannot describe, also
 * because of what "ignore" removed, becomes a problem, so nothing is lost
 * without being said.
 */
final class Translator
{
    private const array UNSIGNED = [
        'tinyInteger' => 'unsignedTinyInteger',
        'smallInteger' => 'unsignedSmallInteger',
        'mediumInteger' => 'unsignedMediumInteger',
        'integer' => 'unsignedInteger',
        'bigInteger' => 'unsignedBigInteger',
    ];

    private const array INDEX_METHODS = [
        'primary' => 'primary',
        'unique' => 'unique',
        'index' => 'index',
        'fulltext' => 'fullText',
        'spatial' => 'spatialIndex',
        'vector' => 'vectorIndex',
    ];

    /**
     * @param  class-string  $blueprint  Asked which methods the installed Laravel has.
     */
    public function __construct(
        private readonly string $blueprint = Blueprint::class,
    ) {}

    public function translate(Database $db, TypeMap $types, Ignore $ignore, string $driver): Translation
    {
        $leftOut = [];
        $ignored = function (string $key) use ($ignore, &$leftOut): bool {
            if (! $ignore->matches($key)) {
                return false;
            }

            $leftOut[$key] = true;

            return true;
        };

        $problems = [];

        foreach ($db->problems as $problem) {
            $table = $problem->table ?? (in_array($problem->kind, ['table', 'partition', 'primary'], true) ? $problem->name : null);

            if ($table !== null && $ignored("table:{$table}")) {
                continue;
            }

            if (! $ignored($problem->key())) {
                $problems[] = $problem;
            }
        }

        $original = [];
        $kept = [];

        foreach ($db->tables as $table) {
            if (! $ignored("table:{$table->name}")) {
                $original[$table->name] = $table;
                $kept[$table->name] = $this->withoutIgnored($table, $ignored);
            }
        }

        usort($kept, fn (Table $a, Table $b): int => strcmp($a->name, $b->name));
        $byName = [];

        foreach ($kept as $table) {
            $byName[$table->name] = $table;
        }

        $chains = [];

        foreach ($kept as $table) {
            if ($this->unwritableTable($table->name, $driver)) {
                $problems[] = new Problem('table', null, $table->name, 'has a name that Laravel cannot read or write');

                continue;
            }

            // MySQL and SQLite cannot create such a table.
            if ($table->columns === []) {
                $problems[] = new Problem('table', null, $table->name, 'has no columns left');
            }

            $chains[$table->name] = $this->chains($table, $original[$table->name], $types, $driver, $problems);
        }

        // By name, not by batch: developers who ran the same migrations in another order get the same file.
        $migrations = $db->migrations;
        sort($migrations, SORT_STRING);

        $chains = $this->matchSignedness($chains, $byName, $driver);
        $tables = [];

        foreach ($kept as $table) {
            if (! isset($chains[$table->name])) {
                continue;
            }

            $tables[] = new TableCalls($table->name, [
                ...$this->optionLines($table),
                ...array_values($chains[$table->name]),
                ...$this->indexLines($table, $chains[$table->name], $driver, $problems),
                ...$this->foreignKeyLines($table, $byName, $original, $ignore, $driver, $problems),
            ]);
        }

        usort($problems, fn (Problem $a, Problem $b): int => strcmp($a->key(), $b->key()) ?: strcmp($a->reason, $b->reason));
        $leftOut = array_keys($leftOut);
        sort($leftOut, SORT_STRING);

        return new Translation($tables, $migrations, $problems, $leftOut, $db->unprefixedTables);
    }

    /**
     * Foreign keys come out in file order.
     *
     * @param  callable(string): bool  $ignored
     */
    private function withoutIgnored(Table $table, callable $ignored): Table
    {
        $foreignKeys = [];

        foreach ($this->identified($table->foreignKeys) as [$identifier, $foreignKey]) {
            if (! $ignored("foreign:{$table->name}.{$identifier}")) {
                $foreignKeys[] = $foreignKey;
            }
        }

        return new Table(
            $table->name,
            array_values(array_filter($table->columns, fn (Column $column): bool => ! $ignored("column:{$table->name}.{$column->name}"))),
            array_values(array_filter($table->indexes, fn (Index $index): bool => ! $ignored($this->indexProblemFor($table, $index, '')->key()))),
            $foreignKeys,
            $table->comment,
            $table->engine,
            $table->collation,
        );
    }

    /**
     * Sorts the keys into file order and names each one. See ForeignKey.
     *
     * @param  list<ForeignKey>  $foreignKeys
     * @return list<array{string, ForeignKey}>
     */
    private function identified(array $foreignKeys): array
    {
        $order = fn (ForeignKey $key): string => implode("\0", [
            $key->name, implode(',', $key->columns), $key->table, implode(',', $key->references),
            $key->onDelete, $key->onUpdate, $key->deferrable, (int) $key->notValid,
        ]);
        usort($foreignKeys, fn (ForeignKey $a, ForeignKey $b): int => strcmp($order($a), $order($b)));

        $seen = [];
        $identified = [];

        foreach ($foreignKeys as $key) {
            $identifier = $key->name ?? implode(',', $key->columns).">{$key->table}.".implode(',', $key->references);
            $count = $seen[$identifier] = ($seen[$identifier] ?? 0) + 1;
            $identified[] = [$count > 1 ? "{$identifier}#{$count}" : $identifier, $key];
        }

        return $identified;
    }

    /**
     * @param  Table  $table  What remains after "ignore".
     * @param  list<Problem>  $problems
     * @return array<string, list<Call>> By column name, in physical order; columns with a problem are missing.
     */
    private function chains(Table $table, Table $original, TypeMap $types, string $driver, array &$problems): array
    {
        $names = array_map(fn (Column $column): string => $column->name, $table->columns);
        $ignoredColumns = array_diff(array_map(fn (Column $column): string => $column->name, $original->columns), $names);
        $chains = [];

        foreach ($table->columns as $column) {
            $problem = fn (string $reason): Problem => new Problem('column', $table->name, $column->name, $reason);
            $mentioned = $this->mentionedColumn($column, $ignoredColumns);

            if ($this->unwritable($column->name) || str_contains($column->name, ',')) {
                $problems[] = $problem('has a name that Laravel cannot write');
            } elseif ($column->autoIncrement && $this->inPrimaryKey($original, $column) && ! $this->inPrimaryKey($table, $column)) {
                $problems[] = $problem('counts up, but its primary key is ignored');
            } elseif ($mentioned !== null) {
                $problems[] = $problem("has an expression that mentions the ignored column {$mentioned}");
            } else {
                $chain = $types->column($column, $table);

                if ($chain instanceof Problem) {
                    $problems[] = $chain;
                } elseif (! method_exists($this->blueprint, $chain[0]->method)) {
                    $problems[] = $problem("needs Blueprint::{$chain[0]->method}(), which the installed Laravel lacks");
                } elseif ($this->declaresKey($chain) && ! $this->inPrimaryKey($table, $column)) {
                    // The type map has to refuse this; nothing else would report the key Laravel adds.
                    $problems[] = $problem('counts up outside the primary key, so Laravel would add a key of its own');
                } elseif (($refused = $this->refused($chain, $driver)) !== null) {
                    // What the inspector already said about the column is enough.
                    if (! $this->reported($problems, $problem($refused)->key())) {
                        $problems[] = $problem($refused);
                    }
                } else {
                    $chains[$column->name] = $chain;
                }
            }
        }

        return $chains;
    }

    /**
     * @param  list<Problem>  $problems
     */
    private function reported(array $problems, string $key): bool
    {
        foreach ($problems as $problem) {
            if ($problem->key() === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * What Phema\Load\LoadBlueprint would refuse on the engine that was read, so
     * that a dump which succeeds loads there again.
     *
     * @param  list<Call>  $chain
     */
    private function refused(array $chain, string $driver): ?string
    {
        foreach ($chain as $position => $call) {
            foreach ($call->arguments as $argument) {
                if ($argument instanceof Raw || ($call->method === 'storedAs' || $call->method === 'virtualAs') && is_string($argument)) {
                    $reason = SqlText::refusal($argument instanceof Raw ? $argument->sql : $argument, $driver);

                    if ($reason !== null) {
                        return "has an expression that {$reason}";
                    }
                }
            }

            $first = $call->arguments[0] ?? null;

            if (($call->method === 'collation' || $call->method === 'charset') && is_string($first) && ! SqlText::isName($first)) {
                return "has a {$call->method} that is not a plain name";
            }

            // The values are written between quotes, already doubled here.
            $values = $position === 0 && ($call->method === 'enum' || $call->method === 'set') ? $call->arguments[1] ?? null : null;

            foreach (is_array($values) ? $values : [] as $value) {
                if (! SqlText::quotes((string) $value, $driver)) {
                    return 'has a value that Laravel cannot write';
                }
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, string>  $names
     */
    private function mentionedColumn(Column $column, array $names): ?string
    {
        $expressions = array_filter([$column->generated, $column->defaultIsExpression ? $column->default : null]);

        foreach ($names as $name) {
            // A quote inside a quoted name is written twice.
            $written = [$name, str_replace('"', '""', $name), str_replace('`', '``', $name), str_replace(']', ']]', $name)];
            $pattern = '/(?<![\p{L}\p{N}_$])(?:'.implode('|', array_map(fn (string $form): string => preg_quote($form, '/'), $written)).')(?![\p{L}\p{N}_$])/iu';

            foreach ($expressions as $expression) {
                // A failed match counts as a mention: the safe side.
                if (preg_match($pattern, $expression) !== 0) {
                    return $name;
                }
            }
        }

        return null;
    }

    private function inPrimaryKey(Table $table, Column $column): bool
    {
        foreach ($table->indexes as $index) {
            if ($index->kind === 'primary' && in_array($column->name, $index->columns, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * MySQL rejects a key whose columns differ in signedness. Engines without
     * it report none, so a referencing column follows what it references,
     * through any number of keys.
     *
     * @param  array<string, array<string, list<Call>>>  $chains
     * @param  array<array-key, Table>  $tables
     * @return array<string, array<string, list<Call>>>
     */
    private function matchSignedness(array $chains, array $tables, string $driver): array
    {
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return $chains;
        }

        do {
            $switched = false;

            foreach ($tables as $table) {
                foreach ($table->foreignKeys as $key) {
                    foreach ($key->columns as $position => $column) {
                        $chain = $chains[$table->name][$column] ?? null;
                        $referenced = $chains[$key->table][$key->references[$position] ?? ''] ?? null;

                        if ($chain === null || $referenced === null
                            || ! isset(self::UNSIGNED[$chain[0]->method]) || ! $this->isUnsigned($referenced[0])) {
                            continue;
                        }

                        $chain[0] = new Call(self::UNSIGNED[$chain[0]->method], $chain[0]->arguments);
                        $chains[$table->name][$column] = $chain;
                        $switched = true;
                    }
                }
            }
        } while ($switched);

        return $chains;
    }

    private function isUnsigned(Call $create): bool
    {
        return str_starts_with($create->method, 'unsigned') || $this->isIncrements($create);
    }

    private function isIncrements(Call $create): bool
    {
        return str_ends_with(strtolower($create->method), 'increments');
    }

    /**
     * @return list<list<Call>>
     */
    private function optionLines(Table $table): array
    {
        $lines = [];

        if ($table->engine !== null) {
            $lines[] = [new Call('engine', [$table->engine])];
        }

        if ($table->collation !== null) {
            // Without it Laravel pairs the collation with the config's charset.
            $lines[] = [new Call('charset', [explode('_', $table->collation)[0]])];
            $lines[] = [new Call('collation', [$table->collation])];
        }

        if ($table->comment !== null) {
            $lines[] = [new Call('comment', [$table->comment])];
        }

        return $lines;
    }

    /**
     * The primary key first, then the others by name.
     *
     * @param  array<string, list<Call>>  $chains
     * @param  list<Problem>  $problems
     * @return list<list<Call>>
     */
    private function indexLines(Table $table, array $chains, string $driver, array &$problems): array
    {
        $indexes = $table->indexes;
        usort($indexes, fn (Index $a, Index $b): int => [$a->kind !== 'primary'] <=> [$b->kind !== 'primary']
            ?: strcmp($a->name, $b->name));

        $columns = array_map(fn (Column $column): string => $column->name, $table->columns);
        $lines = [];

        foreach ($indexes as $index) {
            // Laravel declares the key itself for a lone counting column, and SQLite rejects a second one.
            $declared = $index->kind === 'primary' && count($index->columns) === 1
                && $this->declaresKey($chains[$index->columns[0]] ?? []);
            $reason = $this->indexProblem($index, $columns, $declared, $driver);

            if ($reason !== null) {
                $problems[] = $this->indexProblemFor($table, $index, $reason);
            } elseif (! $declared) {
                $lines[] = $this->indexLine($index);
            }
        }

        return $lines;
    }

    /**
     * A primary key goes by its table: its name is not preserved. See Problem.
     */
    private function indexProblemFor(Table $table, Index $index, string $reason): Problem
    {
        return $index->kind === 'primary'
            ? new Problem('primary', null, $table->name, $reason)
            : new Problem('index', $table->name, $index->name, $reason);
    }

    /**
     * @param  list<Call>  $chain
     */
    private function declaresKey(array $chain): bool
    {
        foreach ($chain as $call) {
            if ($call->method === 'autoIncrement' || $this->isIncrements($call)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $columns  Those of the table.
     */
    private function indexProblem(Index $index, array $columns, bool $declared, string $driver): ?string
    {
        $missing = array_values(array_diff($index->columns, $columns));
        $method = self::INDEX_METHODS[$index->kind];
        // Elsewhere the grammars drop the algorithm, or write SQL the server rejects.
        $takesAlgorithm = match ($driver) {
            'mysql', 'mariadb' => in_array($index->kind, ['primary', 'unique', 'index'], true),
            'pgsql' => $index->kind === 'index',
            default => false,
        };
        $unsupported = array_keys(array_filter([
            'an algorithm' => $index->algorithm !== null && (! $takesAlgorithm || $declared),
            'a language' => $index->language !== null && $index->kind !== 'fulltext',
            '"nulls not distinct"' => $index->nullsNotDistinct && $index->kind !== 'unique',
            'deferrability' => $index->deferrable !== null && $index->kind !== 'unique',
        ]));

        return match (true) {
            $index->kind !== 'primary' && $this->unwritable($index->name) => 'has a name that Laravel cannot write',
            $missing !== [] => "uses the column {$missing[0]}, which is not in the file",
            $unsupported !== [] => "has {$unsupported[0]}, which the schema builder cannot set on it",
            $index->kind === 'vector' && count($index->columns) !== 1 => 'covers several columns, and vectorIndex() takes one',
            ! method_exists($this->blueprint, $method) => "needs Blueprint::{$method}(), which the installed Laravel lacks",
            default => null,
        };
    }

    /**
     * @return list<Call>
     */
    private function indexLine(Index $index): array
    {
        $arguments = match ($index->kind) {
            // Primary key names are not preserved: PostgreSQL ignores them.
            'primary' => [$index->columns],
            'vector' => [$index->columns[0], $index->name],
            default => [$index->columns, $index->name],
        };

        if ($index->algorithm !== null) {
            $arguments = $index->kind === 'primary'
                ? [$index->columns, null, $index->algorithm]
                : [...$arguments, $index->algorithm];
        }

        $line = [new Call(self::INDEX_METHODS[$index->kind], $arguments)];

        if ($index->language !== null) {
            $line[] = new Call('language', [$index->language]);
        }

        if ($index->nullsNotDistinct) {
            $line[] = new Call('nullsNotDistinct', []);
        }

        return [...$line, ...$this->deferrableCalls($index->deferrable)];
    }

    /**
     * @return list<Call>
     */
    private function deferrableCalls(?string $deferrable): array
    {
        return $deferrable === null ? [] : [
            new Call('deferrable', []),
            new Call('initiallyImmediate', [$deferrable === 'immediate']),
        ];
    }

    /**
     * @param  array<array-key, Table>  $tables  What remains, by name.
     * @param  array<array-key, Table>  $original  The same tables before "ignore".
     * @param  list<Problem>  $problems
     * @return list<list<Call>>
     */
    private function foreignKeyLines(Table $table, array $tables, array $original, Ignore $ignore, string $driver, array &$problems): array
    {
        $lines = [];
        $renamed = [];

        // The next dump numbers only the keys that are left.
        foreach ($this->identified($table->foreignKeys) as [$identifier, $key]) {
            if ($key->name === null && $ignore->matches("foreign:{$table->name}.{$identifier}")) {
                $renamed[] = [$key, $identifier];
            }
        }

        // Numbered among all the table's keys, or ignoring "x" would rename "x#2".
        foreach ($this->identified($original[$table->name]->foreignKeys) as [$identifier, $key]) {
            if (! in_array($key, $table->foreignKeys, true)) {
                continue;
            }

            $reason = $this->foreignKeyProblem($key, $table, $tables, $original, $driver);

            foreach ($renamed as [$other, $next]) {
                if ($other === $key) {
                    $reason ??= "would be named {$next} in the next dump, which \"ignore\" leaves out";
                }
            }

            if ($reason !== null) {
                $problems[] = new Problem('foreign', $table->name, $identifier, $reason);

                continue;
            }

            $line = [
                new Call('foreign', $key->name === null ? [$key->columns] : [$key->columns, $key->name]),
                new Call('references', [$key->references]),
                new Call('on', [$key->table]),
            ];

            if ($key->onDelete !== null) {
                $line[] = new Call('onDelete', [$key->onDelete]);
            }

            if ($key->onUpdate !== null) {
                $line[] = new Call('onUpdate', [$key->onUpdate]);
            }

            $line = [...$line, ...$this->deferrableCalls($key->deferrable)];

            if ($key->notValid) {
                $line[] = new Call('notValid', []);
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * @param  array<array-key, Table>  $tables
     * @param  array<array-key, Table>  $original
     */
    private function foreignKeyProblem(ForeignKey $key, Table $table, array $tables, array $original, string $driver): ?string
    {
        if ($key->name !== null && $this->unwritable($key->name)) {
            return 'has a name that Laravel cannot write';
        }

        $missing = array_values(array_diff($key->columns, array_map(fn (Column $column): string => $column->name, $table->columns)));

        if ($missing !== []) {
            return "uses the column {$missing[0]}, which is not in the file";
        }

        $target = $tables[$key->table] ?? null;

        if ($target === null) {
            return "references the table {$key->table}, which is not in the file";
        }

        // A table with such a name is a problem of its own, and was not read.
        if (! $this->unwritableTable($target->name, $driver)) {
            $missing = array_values(array_diff($key->references, array_map(fn (Column $column): string => $column->name, $target->columns)));

            if ($missing !== []) {
                return "references the column {$key->table}.{$missing[0]}, which is not in the file";
            }

            // PostgreSQL and SQL Server cannot have a key without one; elsewhere only "ignore" can take it away.
            if (! $this->hasUniqueKey($target, $key->references)
                && (in_array($driver, ['pgsql', 'sqlsrv'], true) || $this->hasUniqueKey($original[$key->table], $key->references))) {
                return "references columns of {$key->table} that have no unique or primary key in the file";
            }

            if (in_array($driver, ['mysql', 'mariadb'], true) && ! $this->hasIndex($target, $key->references)) {
                return "references columns of {$key->table} that no index in the file starts with";
            }
        }

        if (in_array($driver, ['mysql', 'mariadb'], true) && ! $this->hasIndex($table, $key->columns)) {
            return 'has no index in the file, so the server would add one of its own';
        }

        return null;
    }

    /**
     * @param  list<string>  $columns
     */
    private function hasUniqueKey(Table $table, array $columns): bool
    {
        sort($columns);

        foreach ($table->indexes as $index) {
            $indexed = $index->columns;
            sort($indexed);

            // PostgreSQL does not let a key reference a deferrable one.
            if (in_array($index->kind, ['primary', 'unique'], true) && $index->deferrable === null && $indexed === $columns) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $columns
     */
    private function hasIndex(Table $table, array $columns): bool
    {
        foreach ($table->indexes as $index) {
            if (in_array($index->kind, ['primary', 'unique', 'index'], true)
                && array_slice($index->columns, 0, count($columns)) === $columns) {
                return true;
            }
        }

        return false;
    }

    /**
     * Laravel puts table names into its queries unescaped, so such a table
     * cannot be read, and it splits "a.b" and "a as b" into two names.
     */
    private function unwritableTable(string $name, string $driver): bool
    {
        return str_contains($name, '.') || stripos($name, ' as ') !== false || str_contains($name, "'") || $name === '*'
            || (str_contains($name, '\\') && (in_array($driver, ['mysql', 'mariadb'], true)
                || ($driver === 'pgsql' && strpbrk($name, '?:') !== false)));
    }

    /** For columns, indexes and keys: "->" reads as a JSON path and "*" as every column. */
    private function unwritable(string $name): bool
    {
        return str_contains($name, '.') || stripos($name, ' as ') !== false || str_contains($name, '->') || $name === '*';
    }
}
