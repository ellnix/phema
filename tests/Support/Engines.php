<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Connection settings, reachability and per-worktree database names for the
 * containers started by compose.yml.
 */
final class Engines
{
    private static ?EnginePlan $plan = null;

    /**
     * Resolve this run's engine plan.
     *
     * Tests must use only(), which rejects unknown engine names.
     */
    public static function plan(): EnginePlan
    {
        return self::$plan ??= EngineSelection::fromEnvironment()->plan(self::connectionError(...));
    }

    /**
     * Resolve the engines requested by a test against this run's plan.
     *
     * Every engine test must go through this method so unknown names throw.
     */
    public static function only(string ...$engines): EnginePlan
    {
        $engines = array_values(array_unique($engines));

        if ($engines === []) {
            throw new InvalidArgumentException('At least one engine name is required.');
        }

        foreach ($engines as $engine) {
            if (! in_array($engine, EngineSelection::SUPPORTED, true)) {
                throw new InvalidArgumentException("Unknown engine [{$engine}].");
            }
        }

        $plan = self::plan();
        $run = [];
        $skip = [];

        foreach ($engines as $engine) {
            if (in_array($engine, $plan->run, true)) {
                $run[] = $engine;
            } elseif (isset($plan->skip[$engine])) {
                $skip[$engine] = $plan->skip[$engine];
            }
        }

        return new EnginePlan($run, $skip);
    }

    /**
     * The engine for tests of a command that need one database and no engine in
     * particular: SQLite, but SQL Server in a run that is for SQL Server alone,
     * so that its job runs them on its server.
     */
    public static function forCommands(): string
    {
        return self::only('sqlite')->run === [] && self::only('sqlsrv')->run !== [] ? 'sqlsrv' : 'sqlite';
    }

    /**
     * The connection error for an engine, or null when it is reachable.
     */
    public static function connectionError(string $engine): ?string
    {
        try {
            if ($engine === 'sqlite') {
                new PDO('sqlite::memory:');

                return null;
            }

            $server = self::server($engine);
            $dsn = match ($engine) {
                'mysql', 'mariadb' => sprintf('mysql:host=%s;port=%d', $server['host'], $server['port']),
                'pgsql' => sprintf('pgsql:host=%s;port=%d;dbname=postgres;connect_timeout=1', $server['host'], $server['port']),
                // pdo_sqlsrv has no timeout attribute.
                'sqlsrv' => self::sqlServerDsn($server, 1),
                default => throw new InvalidArgumentException("Unsupported engine [{$engine}]."),
            };

            $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
            if (in_array($engine, ['mysql', 'mariadb'], true)) {
                $options[PDO::ATTR_TIMEOUT] = 1;
            }

            $pdo = new PDO($dsn, $server['user'], $server['password'], $options);
            $pdo->query('select 1');

            return null;
        } catch (PDOException $exception) {
            return $exception->getMessage();
        }
    }

    /**
     * The Laravel database connection config for an engine and database.
     *
     * @return array<string, mixed>
     */
    public static function connectionConfig(string $engine, string $database): array
    {
        if ($engine === 'sqlite') {
            return [
                'driver' => 'sqlite',
                'database' => $database,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ];
        }

        $server = self::server($engine);

        if ($engine === 'pgsql') {
            return [
                'driver' => 'pgsql',
                'host' => $server['host'],
                'port' => $server['port'],
                'database' => $database,
                'username' => $server['user'],
                'password' => $server['password'],
                'charset' => 'utf8',
                'prefix' => '',
                'prefix_indexes' => true,
                'search_path' => 'public',
                'sslmode' => 'prefer',
            ];
        }

        if ($engine === 'sqlsrv') {
            return [
                'driver' => 'sqlsrv',
                'host' => $server['host'],
                'port' => $server['port'],
                'database' => $database,
                'username' => $server['user'],
                'password' => $server['password'],
                'charset' => 'utf8',
                'prefix' => '',
                'prefix_indexes' => true,
                // The container signs its own certificate.
                'trust_server_certificate' => true,
                // Where unixODBC pools connections, it hands a closed one out again for the same
                // settings, also one whose session a database drop has ended. No two are alike.
                'appname' => 'phema-'.bin2hex(random_bytes(6)),
            ];
        }

        return [
            'driver' => $engine === 'mariadb' ? 'mariadb' : 'mysql',
            'host' => $server['host'],
            'port' => $server['port'],
            'database' => $database,
            'username' => $server['user'],
            'password' => $server['password'],
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
        ];
    }

    public static function databaseName(string $which = 'a'): string
    {
        if (! in_array($which, ['a', 'b'], true)) {
            throw new InvalidArgumentException("Database suffix must be [a] or [b], got [{$which}].");
        }

        return sprintf('phema_%s_%s_%s', self::worktreeHash(), self::worker(), $which);
    }

    public static function sqliteDatabasePath(string $name): string
    {
        self::assertIdentifier($name);

        return sys_get_temp_dir().DIRECTORY_SEPARATOR.$name;
    }

    public static function createDatabase(string $engine, string $name): void
    {
        self::assertIdentifier($name);
        self::assertEngine($engine);

        if ($engine === 'sqlite') {
            self::deleteSqliteDatabase($name);
            $path = self::sqliteDatabasePath($name);

            if (file_put_contents($path, '') === false) {
                throw new RuntimeException("Could not create SQLite database [{$path}].");
            }

            return;
        }

        $pdo = self::adminPdo($engine);

        match ($engine) {
            'mysql', 'mariadb' => $pdo->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"),
            'pgsql' => $pdo->exec("CREATE DATABASE \"{$name}\""),
            'sqlsrv' => $pdo->exec("CREATE DATABASE [{$name}]"),
            default => throw new InvalidArgumentException("Unsupported engine [{$engine}]."),
        };
    }

    public static function dropDatabase(string $engine, string $name): void
    {
        self::assertIdentifier($name);
        self::assertEngine($engine);

        if ($engine === 'sqlite') {
            self::deleteSqliteDatabase($name);

            return;
        }

        $pdo = self::adminPdo($engine);

        match ($engine) {
            'mysql', 'mariadb' => $pdo->exec("DROP DATABASE IF EXISTS `{$name}`"),
            'pgsql' => $pdo->exec("DROP DATABASE IF EXISTS \"{$name}\" WITH (FORCE)"),
            'sqlsrv' => self::dropSqlServerDatabase($pdo, $name),
            default => throw new InvalidArgumentException("Unsupported engine [{$engine}]."),
        };
    }

    /**
     * SQL Server drops no database that a session is in, so the sessions are
     * ended first. Left to SINGLE_USER, which would end them too, that takes
     * three seconds instead of milliseconds; it is still needed for one that
     * has arrived since.
     */
    private static function dropSqlServerDatabase(PDO $pdo, string $name): void
    {
        $statement = $pdo->prepare('select db_id(?)');
        $statement->execute([$name]);

        if ($statement->fetchColumn() === null) {
            return;
        }

        self::endSqlServerSessions($pdo, $name);
        $pdo->exec("ALTER DATABASE [{$name}] SET SINGLE_USER WITH ROLLBACK IMMEDIATE");
        $pdo->exec("DROP DATABASE [{$name}]");
    }

    private static function endSqlServerSessions(PDO $pdo, string $name): void
    {
        $statement = $pdo->prepare('select session_id from sys.dm_exec_sessions where database_id = db_id(?) and session_id <> @@spid and is_user_process = 1');
        $statement->execute([$name]);

        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $session) {
            if (! is_numeric($session)) {
                continue;
            }

            try {
                $pdo->exec('KILL '.(int) $session);
            } catch (PDOException $exception) {
                // "Not an active process ID": it ended by itself after the query.
                if (($exception->errorInfo[1] ?? null) !== 6106) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * @param  array{host: string, port: int, user: string, password: string}  $server
     */
    private static function sqlServerDsn(array $server, int $loginTimeout): string
    {
        return sprintf('sqlsrv:Server=%s,%d;LoginTimeout=%d;TrustServerCertificate=1', $server['host'], $server['port'], $loginTimeout);
    }

    private static function adminPdo(string $engine): PDO
    {
        $server = self::server($engine);

        $dsn = match ($engine) {
            'mysql', 'mariadb' => sprintf('mysql:host=%s;port=%d', $server['host'], $server['port']),
            'pgsql' => sprintf('pgsql:host=%s;port=%d;dbname=postgres', $server['host'], $server['port']),
            'sqlsrv' => self::sqlServerDsn($server, 15),
            default => throw new InvalidArgumentException("Unsupported engine [{$engine}]."),
        };

        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        if (in_array($engine, ['mysql', 'mariadb'], true)) {
            $options[PDO::ATTR_TIMEOUT] = 5;
        }

        return new PDO($dsn, $server['user'], $server['password'], $options);
    }

    /**
     * @return array{host: string, port: int, user: string, password: string}
     */
    private static function server(string $engine): array
    {
        $port = match ($engine) {
            'mysql' => (int) (getenv('PHEMA_MYSQL_PORT') ?: 13306),
            'mariadb' => (int) (getenv('PHEMA_MARIADB_PORT') ?: 13307),
            'pgsql' => (int) (getenv('PHEMA_POSTGRES_PORT') ?: 15432),
            'sqlsrv' => (int) (getenv('PHEMA_SQLSERVER_PORT') ?: 11433),
            default => throw new InvalidArgumentException("Unsupported engine [{$engine}]."),
        };

        return [
            'host' => '127.0.0.1',
            'port' => $port,
            'user' => match ($engine) {
                'pgsql' => 'phema',
                'sqlsrv' => 'sa',
                default => 'root',
            },
            'password' => $engine === 'sqlsrv' ? 'Phema-password-1' : 'phema',
        ];
    }

    private static function worktreeHash(): string
    {
        $path = realpath(dirname(__DIR__, 2));

        if ($path === false) {
            throw new RuntimeException('Cannot resolve the worktree path.');
        }

        return substr(hash('sha256', $path), 0, 12);
    }

    private static function worker(): string
    {
        $worker = getenv('TEST_TOKEN');
        if ($worker === false || $worker === '') {
            return '1';
        }

        $clean = preg_replace('/[^A-Za-z0-9]/', '', $worker);

        return $clean === null || $clean === '' ? '1' : $clean;
    }

    private static function assertEngine(string $engine): void
    {
        if (! in_array($engine, EngineSelection::SUPPORTED, true)) {
            throw new InvalidArgumentException("Unsupported engine [{$engine}].");
        }
    }

    private static function assertIdentifier(string $name): void
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
            throw new InvalidArgumentException("Invalid database name [{$name}].");
        }
    }

    private static function deleteSqliteDatabase(string $name): void
    {
        $path = self::sqliteDatabasePath($name);

        foreach ([$path, "{$path}-journal", "{$path}-wal", "{$path}-shm"] as $file) {
            if (is_file($file) && ! unlink($file)) {
                throw new RuntimeException("Could not delete SQLite database file [{$file}].");
            }
        }
    }
}
