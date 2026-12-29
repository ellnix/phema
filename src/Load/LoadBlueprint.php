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
     * @var array<int, list<array{string, ForeignKeyDefinition}>>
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
        self::$deferred[spl_object_id($this->connection)][] = [$this->table, $foreign];

        return $foreign;
    }

    public function build(): void
    {
        try {
            $this->ensureExtensionsExist();
            $this->escapeMySqlStrings();

            parent::build();
        } catch (Throwable $exception) {
            if ($exception instanceof LoadFailed) {
                throw $exception;
            }

            throw LoadFailed::forTable($this->table, $this->connection->getDriverName(), $exception);
        }
    }

    public static function buildDeferred(Connection $connection): void
    {
        $key = spl_object_id($connection);

        foreach (self::$deferred[$key] ?? [] as [$table, $foreign]) {
            $blueprint = new self($connection, $table);
            $blueprint->commands = [$foreign];
            $blueprint->build();
        }

        unset(self::$deferred[$key]);
    }

    public static function clearDeferred(Connection $connection): void
    {
        unset(self::$deferred[spl_object_id($connection)]);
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
