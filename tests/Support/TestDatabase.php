<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * A fresh, empty database of this worktree registered as its own Laravel connection.
 *
 * Typical use:
 *
 *     $databases = [];
 *     try {
 *         $a = $databases[] = TestDatabase::fresh($engine, 'a');
 *         $b = $databases[] = TestDatabase::fresh($engine, 'b');
 *         // $a->connection and $b->connection are open at once.
 *     } finally {
 *         TestDatabase::dropAll($databases);
 *     }
 */
final readonly class TestDatabase
{
    public function __construct(
        public string $engine,
        public string $which,
        public string $name,
        public string $connection,
    ) {}

    /**
     * @param  array<string, mixed>  $settings  Replace those of the engine's connection, such as "prefix".
     */
    public static function fresh(string $engine, string $which = 'a', array $settings = []): self
    {
        if (! in_array($engine, EngineSelection::SUPPORTED, true)) {
            throw new InvalidArgumentException("Unknown engine [{$engine}].");
        }

        $name = Engines::databaseName($which);
        $connection = "phema_{$engine}_{$which}";
        $database = $engine === 'sqlite' ? Engines::sqliteDatabasePath($name) : $name;

        Engines::dropDatabase($engine, $name);
        Engines::createDatabase($engine, $name);

        try {
            config([
                "database.connections.{$connection}" => array_replace(Engines::connectionConfig($engine, $database), $settings),
            ]);
            DB::purge($connection);
        } catch (Throwable $exception) {
            Engines::dropDatabase($engine, $name);

            throw $exception;
        }

        return new self($engine, $which, $name, $connection);
    }

    public function currentDatabaseName(): string
    {
        $pdo = $this->pdo();

        if ($this->engine === 'sqlite') {
            $statement = $pdo->query('PRAGMA database_list');
            if ($statement === false) {
                throw new RuntimeException('Could not read the SQLite database list.');
            }

            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (is_array($row) && ($row['name'] ?? null) === 'main') {
                    $file = $row['file'] ?? null;
                    if (! is_string($file) || $file === '') {
                        throw new RuntimeException('The SQLite main database has no file.');
                    }

                    return basename($file);
                }
            }

            throw new RuntimeException('The SQLite main database is missing.');
        }

        $query = match ($this->engine) {
            'pgsql' => 'select current_database()',
            'sqlsrv' => 'select db_name()',
            default => 'select database()',
        };
        $statement = $pdo->query($query);
        if ($statement === false) {
            throw new RuntimeException("Could not read the current database name: {$query}");
        }

        $value = $statement->fetchColumn();
        if (! is_string($value)) {
            throw new RuntimeException("The current database name was not a string: {$query}");
        }

        return $value;
    }

    public function serverVersion(): string
    {
        $query = match ($this->engine) {
            'mysql', 'mariadb' => 'select version()',
            'pgsql' => 'show server_version',
            // A sql_variant unless cast.
            'sqlsrv' => "select cast(serverproperty('ProductVersion') as nvarchar(128))",
            'sqlite' => 'select sqlite_version()',
            default => throw new InvalidArgumentException("Unknown engine [{$this->engine}]."),
        };

        $statement = $this->pdo()->query($query);
        if ($statement === false) {
            throw new RuntimeException("Could not read the server version: {$query}");
        }

        $value = $statement->fetchColumn();
        if (! is_string($value)) {
            throw new RuntimeException("The server version was not a string: {$query}");
        }

        return $value;
    }

    public function drop(): void
    {
        DB::purge($this->connection);
        Engines::dropDatabase($this->engine, $this->name);
    }

    /**
     * Attempt every drop even if one fails.
     *
     * @param  iterable<self>  $databases
     */
    public static function dropAll(iterable $databases): void
    {
        $failure = null;

        foreach ($databases as $database) {
            try {
                $database->drop();
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    private function pdo(): PDO
    {
        return DB::connection($this->connection)->getPdo();
    }
}
