<?php

declare(strict_types=1);

namespace Phema\Load;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use Illuminate\Database\Grammar;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Database\Schema\ForeignKeyDefinition;
use PDO;
use Phema\PdoParser;
use Phema\SqlText;
use RuntimeException;
use Throwable;

/**
 * Adapts a dumped schema to what each engine can execute safely.
 */
final class LoadBlueprint extends Blueprint
{
    /**
     * Foreign keys wait until every table exists, except where SQLite requires
     * them in the CREATE TABLE statement itself.
     *
     * @var list<array{Connection, string, ForeignKeyDefinition}>
     */
    private static array $deferred = [];

    /**
     * @param  string|list<string>  $columns
     */
    public function foreign($columns, $name = null): ForeignKeyDefinition
    {
        $foreign = parent::foreign($columns, $name);

        if ($this->connection->getDriverName() === 'sqlite') {
            return $foreign;
        }

        array_pop($this->commands);
        self::$deferred[] = [$this->connection, $this->table, $foreign];

        return $foreign;
    }

    public function build(): void
    {
        try {
            $this->escapeMySqlStrings();
            $this->encloseDefaults();

            $this->send($this->toSql());
        } catch (Throwable $exception) {
            throw LoadFailed::forTable($this->table, $this->connection->getDriverName(), $exception);
        }
    }

    /**
     * Prepared, as Laravel sends them, except where PDO would rewrite one:
     * that one goes unprepared, which also runs whatever follows a ";".
     * Emulated prepares do the same. The grammar quotes strings and names, but
     * copies expressions, so there those must not be able to end a statement.
     *
     * @param  array<mixed>  $statements  Compiled by Laravel's grammar.
     */
    private function send(array $statements): void
    {
        /** @var list<literal-string> $statements */
        $unprepared = array_map(fn (string $sql): bool => PdoParser::misreads($this->connection, $sql), $statements);

        $this->refuseUnquotedEnumNames();
        $this->refuseWhatLeavesItsPlace();

        if (in_array(true, $unprepared, true) || $this->emulatesPrepares()) {
            $this->refuseWhatEndsAStatement();
        }

        $this->ensureExtensionsExist();

        foreach ($statements as $number => $statement) {
            $unprepared[$number]
                ? $this->connection->unprepared($statement)
                : $this->connection->statement($statement);
        }
    }

    /**
     * Whether PDO puts the values in itself and sends the text as one query,
     * which also runs whatever follows a ";". SQLite's driver has no such mode.
     */
    private function emulatesPrepares(): bool
    {
        return $this->connection->getDriverName() !== 'sqlite'
            && (bool) $this->connection->getPdo()->getAttribute(PDO::ATTR_EMULATE_PREPARES);
    }

    private function refuseWhatEndsAStatement(): void
    {
        $remedy = PHP_VERSION_ID < 80400
            ? 'It can be loaded on PHP 8.4 or later without emulated prepares.'
            : 'It can be loaded without emulated prepares.';

        foreach ($this->copied() as [$where, $sql, $kind]) {
            // An enum's values are known to stay between their quotes, where a ";" is only text.
            if ($kind !== 'value' && str_contains($sql, ';')) {
                throw new RuntimeException("{$where} has a \";\", which could run as a statement of its own. {$remedy}");
            }
        }
    }

    /**
     * The grammar writes a default bare, where "lower('x') check (1 = 0)" would
     * constrain the column. In parentheses it can only be a value. One that
     * does not stay in its place is left as it is, to be refused.
     */
    private function encloseDefaults(): void
    {
        $driver = $this->connection->getDriverName();

        foreach ($this->getAddedColumns() as $column) {
            $default = $column->get('default');

            if (! $default instanceof Expression) {
                continue;
            }

            $sql = (string) $default->getValue($this->grammar);

            if (SqlText::refusal($sql, $driver) === null && ! SqlText::isBareDefault($sql, $driver)) {
                $column->set('default', $this->enclosed($sql));
            }
        }
    }

    private function enclosed(string $sql): Expression
    {
        return new class("({$sql})") implements Expression
        {
            public function __construct(private readonly string $sql) {}

            public function getValue(Grammar $grammar): string
            {
                return $this->sql;
            }
        };
    }

    /**
     * Expressions, and whatever else the grammar writes as it is, must stay in
     * the place they are written to: the target may read them differently from
     * the database they come from. This needs no ";" to matter, since a string
     * that ends early lets the rest close the column list and comment out what
     * follows.
     */
    private function refuseWhatLeavesItsPlace(): void
    {
        $driver = $this->connection->getDriverName();

        foreach ($this->copied() as [$where, $sql, $kind]) {
            $reason = match ($kind) {
                'expression' => SqlText::refusal($sql, $driver),
                'name' => SqlText::isName($sql) ? null : 'is not a plain name',
                'number' => is_numeric($sql) ? null : 'is not a number',
                // Laravel's own for a vector index, or a plain name.
                'operator' => SqlText::isName($sql) || preg_match('/^M=\d+ DISTANCE=(?:cosine|euclidean)$/D', $sql) === 1
                    ? null : 'is not an operator class',
                'update' => preg_match('/^current_timestamp(?:\(\d*\))?$/iD', $sql) === 1 ? null : 'is not CURRENT_TIMESTAMP',
                'value' => SqlText::quotes($sql, $driver) ? null : 'does not stay between the quotes Laravel puts around it',
                'action' => in_array(strtolower($sql), ['cascade', 'restrict', 'set null', 'set default', 'no action'], true) ? null : 'is not a foreign key action',
            };

            if ($reason !== null) {
                throw new RuntimeException("{$where} {$reason}, so this database could read it differently from the one it was dumped from.");
            }
        }
    }

    /**
     * Laravel writes an enum column's name into its check between double
     * quotes as it is. SQLite would even run the part before a ";" and drop
     * the rest of the table without a word.
     */
    private function refuseUnquotedEnumNames(): void
    {
        $driver = $this->connection->getDriverName();

        foreach ($this->getAddedColumns() as $column) {
            $name = $column->get('name');

            if ($column->get('type') === 'enum' && is_string($name) && str_contains($name, '"') && in_array($driver, ['pgsql', 'sqlite'], true)) {
                throw new RuntimeException("Laravel cannot write the enum column [{$name}], whose name has a double quote.");
            }
        }
    }

    /**
     * What the grammar writes into the SQL as it is: expressions, the names and
     * numbers it does not quote and the values of an enum. Foreign keys that
     * wait for the other tables are included.
     *
     * @return list<array{string, string, 'expression'|'name'|'number'|'operator'|'update'|'value'|'action'}> What it is, the text and how it is written.
     */
    private function copied(): array
    {
        $copied = [];

        foreach (['engine' => $this->engine, 'charset' => $this->charset, 'collation' => $this->collation] as $option => $value) {
            if ($value !== null) {
                $copied[] = ["The table's {$option}", $value, 'name'];
            }
        }

        $foreignKeys = array_column(array_filter(self::$deferred, fn (array $deferred): bool => $deferred[1] === $this->getTable()), 2);

        foreach ([...$this->getAddedColumns(), ...$this->getCommands(), ...$foreignKeys] as $definition) {
            $name = $definition->get('name');
            $name = $name !== null && is_string($name) ? $name : (is_string($index = $definition->get('index')) ? $index : '');
            $type = $definition->get('type');

            foreach ($definition->getAttributes() as $key => $value) {
                $key = (string) $key;

                foreach (is_array($value) ? $value : [$value] as $part) {
                    $expression = $part instanceof Expression;

                    if ($expression) {
                        $part = $part->getValue($this->grammar);
                    }

                    if (! is_string($part) && ! $expression) {
                        continue;
                    }

                    $kind = match (true) {
                        // A foreign key's is an action, a column's the time of the change.
                        $key === 'onUpdate' => $definition instanceof ForeignKeyDefinition ? 'action' : 'update',
                        $key === 'onDelete' => 'action',
                        in_array($key, ['storedAs', 'virtualAs', 'storedAsJson', 'virtualAsJson', 'generatedAs', 'definition'], true) => 'expression',
                        in_array($key, ['collation', 'charset', 'algorithm', 'language', 'subtype', 'lock'], true) => 'name',
                        in_array($key, ['length', 'precision', 'total', 'places', 'srid', 'dimensions'], true) => 'number',
                        // A column's first counter value, which MySQL gets in a statement of its own.
                        in_array($key, ['from', 'startingValue'], true) && $definition instanceof ColumnDefinition => 'number',
                        $expression => 'expression',
                        $key === 'operatorClass' => 'operator',
                        $key === 'allowed' && ($type === 'enum' || $type === 'set') => 'value',
                        default => null,
                    };

                    if ($kind !== null && $part !== '') {
                        $copied[] = ["[{$name}] ({$key})", (string) $part, $kind];
                    }
                }
            }
        }

        return $copied;
    }

    public static function buildDeferred(): void
    {
        foreach (self::$deferred as [$connection, $table, $foreign]) {
            $blueprint = new self($connection, $table);
            $blueprint->commands = [$foreign];
            $blueprint->build();
        }

        self::$deferred = [];
    }

    /**
     * Suspend an outer load while a nested definition runs.
     *
     * @return list<array{Connection, string, ForeignKeyDefinition}>
     */
    public static function suspendDeferred(): array
    {
        $deferred = self::$deferred;
        self::$deferred = [];

        return $deferred;
    }

    /**
     * @param  list<array{Connection, string, ForeignKeyDefinition}>  $deferred
     */
    public static function restoreDeferred(array $deferred): void
    {
        self::$deferred = $deferred;
    }

    private function ensureExtensionsExist(): void
    {
        if ($this->connection->getDriverName() !== 'pgsql') {
            return;
        }

        $extensions = [];

        foreach ($this->getAddedColumns() as $column) {
            $extension = match ($column->get('type')) {
                'vector' => 'vector',
                'geometry', 'geography' => 'postgis',
                default => null,
            };

            if ($extension !== null) {
                $extensions[$extension] = true;
            }
        }

        foreach (array_keys($extensions) as $extension) {
            $name = $this->grammar->wrap($extension);
            $this->connection->statement("create extension if not exists {$name}");
        }
    }

    /**
     * MySQL consumes backslashes in SQL strings, unlike the file's PHP value.
     */
    private function escapeMySqlStrings(): void
    {
        if (! in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach ($this->getAddedColumns() as $column) {
            $default = $column->get('default');

            if (is_string($default)) {
                $column->set('default', str_replace('\\', '\\\\', $default));
            }
        }

        foreach ($this->commands as $command) {
            $comment = $command->get('comment');

            if ($command->get('name') === 'tableComment' && is_string($comment)) {
                $command->set('comment', str_replace('\\', '\\\\', $comment));
            }
        }
    }
}
