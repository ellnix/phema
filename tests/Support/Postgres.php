<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use Illuminate\Database\Grammar;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use PDO;
use Phema\Model\Column;
use Phema\Model\Table;
use Phema\Read\PostgresInspector;
use Phema\Translate\Call;
use Phema\Translate\Raw;
use RuntimeException;

/**
 * Reads single tables the way the schema reader does, and runs type map chains.
 */
final class Postgres
{
    /** @var array<string, TestDatabase> By suffix. */
    private static array $databases = [];

    public static function dropAll(): void
    {
        $databases = self::$databases;
        self::$databases = [];
        TestDatabase::dropAll($databases);
    }

    /**
     * A fresh database made from raw DDL, dropped by dropAll().
     */
    public static function database(string $sql, string $which = 'a'): TestDatabase
    {
        $database = self::$databases[$which] = TestDatabase::fresh('pgsql', $which);
        // The DDL is a test's own text, never input.
        self::connection($database)->getPdo()->exec($sql);

        return $database;
    }

    /**
     * The major version, for DDL that older servers do not know.
     */
    public static function version(): int
    {
        return (int) self::database('select 1')->serverVersion();
    }

    /**
     * The major version while tests are still being registered, when there is no application yet.
     */
    public static function runningVersion(): int
    {
        $config = Engines::connectionConfig('pgsql', 'postgres');
        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=postgres', self::setting($config, 'host'), self::setting($config, 'port')),
            self::setting($config, 'username'),
            self::setting($config, 'password'),
        );
        $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);

        return is_string($version) ? (int) $version : throw new RuntimeException('The server tells no version.');
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function setting(array $config, string $key): string
    {
        $value = $config[$key] ?? null;

        return is_string($value) || is_int($value) ? (string) $value : throw new RuntimeException("The connection has no {$key}.");
    }

    public static function connectionNamed(string $name): Connection
    {
        return DB::connection($name);
    }

    /**
     * Opens the connection anew, so that settings of the database take effect.
     */
    public static function reconnect(string $name): void
    {
        DB::purge($name);
    }

    public static function connection(TestDatabase $database): Connection
    {
        return DB::connection($database->connection);
    }

    public static function table(Connection $connection, string $name): Table
    {
        $inspector = new PostgresInspector;
        $facts = $inspector->columnFacts($connection)[$name] ?? [];
        $columns = [];

        foreach ($connection->getSchemaBuilder()->getColumns($name) as $column) {
            $fact = $facts[$column['name']] ?? [];

            $columns[] = new Column(
                name: $column['name'],
                type: $column['type'],
                nullable: $column['nullable'],
                default: $fact['default'] ?? null,
                defaultIsExpression: $fact['defaultIsExpression'] ?? false,
                autoIncrement: $fact['autoIncrement'] ?? false,
                identity: $fact['identity'] ?? null,
                collation: $fact['collation'] ?? null,
                comment: $column['comment'],
                generated: $fact['generated'] ?? null,
                stored: $fact['stored'] ?? false,
                onUpdate: null,
                invisible: false,
                srid: null,
                enum: $fact['enum'] ?? null,
            );
        }

        return Make::table($name, $columns, $inspector->indexes($connection)[$name] ?? []);
    }

    /**
     * @param  list<Call>  $chain
     */
    public static function apply(Blueprint $table, array $chain): void
    {
        $target = $table;

        foreach ($chain as $call) {
            $arguments = array_map(
                fn (mixed $argument): mixed => $argument instanceof Raw ? self::raw($argument) : $argument,
                $call->arguments,
            );
            /** @var object $target */
            $target = $target->{$call->method}(...$arguments);
        }
    }

    /**
     * DB::raw() for SQL that was read from a server.
     */
    private static function raw(Raw $raw): Expression
    {
        return new class($raw->sql) implements Expression
        {
            public function __construct(private readonly string $sql) {}

            public function getValue(Grammar $grammar): string
            {
                return $this->sql;
            }
        };
    }
}
