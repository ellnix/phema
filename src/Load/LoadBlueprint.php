<?php

declare(strict_types=1);

namespace Phema\Load;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ForeignKeyDefinition;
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
            $this->ensureExtensionsExist();
            $this->escapeMySqlStrings();

            // Not Blueprint::build(), which prepares each statement: before PHP 8.4, PDO's parser for
            // parameters takes a backslash for an escape everywhere and does not know backticks, so it
            // can lose track of the strings and replace a "?" or ":name" inside one.
            /** @var list<literal-string> $statements Compiled by Laravel's grammar. */
            $statements = $this->toSql();

            foreach ($statements as $statement) {
                $this->connection->unprepared($statement);
            }
        } catch (Throwable $exception) {
            throw LoadFailed::forTable($this->table, $this->connection->getDriverName(), $exception);
        }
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
