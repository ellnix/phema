<?php

declare(strict_types=1);

namespace Phema\Load;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ForeignKeyDefinition;
use PDO;
use Phema\PdoParser;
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
     * SQLite runs the first statement of a prepared text and drops the rest.
     */
    private function emulatesPrepares(): bool
    {
        return $this->connection->getDriverName() !== 'sqlite'
            && (bool) $this->connection->getPdo()->getAttribute(PDO::ATTR_EMULATE_PREPARES);
    }

    private function refuseWhatEndsAStatement(): void
    {
        $remedy = 'It can be loaded on PHP 8.4 or later without emulated prepares.';
        $table = [$this->engine, $this->charset, $this->collation];

        foreach ([...$this->getAddedColumns(), ...$this->getCommands()] as $definition) {
            $name = $definition->get('name');
            $name = is_string($name) ? $name : '';

            foreach ($this->copied($definition->getAttributes()) as $sql) {
                if (str_contains($sql, ';')) {
                    throw new RuntimeException("[{$name}] has an expression with \";\", which could run as a statement of its own. {$remedy}");
                }
            }
        }

        foreach ($table as $sql) {
            if (str_contains((string) $sql, ';')) {
                throw new RuntimeException("The table's engine, charset or collation has a \";\". {$remedy}");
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
     * What the grammar copies into the SQL as it is: expressions, and the few
     * names it does not quote safely.
     *
     * @param  array<array-key, mixed>  $attributes
     * @return list<string>
     */
    private function copied(array $attributes): array
    {
        $copied = [];

        foreach ($attributes as $key => $value) {
            foreach (is_array($value) ? $value : [$value] as $part) {
                if ($part instanceof Expression) {
                    $part = $part->getValue($this->grammar);
                } elseif (! in_array($key, ['storedAs', 'virtualAs', 'collation', 'charset', 'algorithm', 'language', 'operatorClass', 'onDelete', 'onUpdate'], true)) {
                    continue;
                }

                if (is_string($part)) {
                    $copied[] = $part;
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
