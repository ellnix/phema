<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\SQLiteConnection;
use PDO;

/**
 * pretend() and usingConnection() as Laravel 12.20 has them: what throws
 * through them leaves their state behind.
 */
final class CarelessLaravel
{
    public static function install(): void
    {
        Connection::resolverFor('sqlite', fn (Closure|PDO $pdo, string $database, string $prefix, array $config): SQLiteConnection => new class($pdo, $database, $prefix, $config) extends SQLiteConnection
        {
            /** @return array<mixed> */
            public function pretend(Closure $callback): array
            {
                $logging = $this->loggingQueries;
                $this->enableQueryLog();
                $this->queryLog = [];
                $this->pretending = true;
                $callback($this);
                $this->pretending = false;
                $this->loggingQueries = $logging;

                return $this->queryLog;
            }
        });

        // Under its class name too, which some ask for.
        app()->alias('migrator', Migrator::class);
        app()->instance('migrator', new class(app('migration.repository'), app('db'), app('files'), app('events')) extends Migrator
        {
            public function usingConnection($name, callable $callback): mixed
            {
                $previous = $this->resolver->getDefaultConnection();
                $this->setConnection($name);
                $result = $callback();
                $this->setConnection($previous);

                return $result;
            }
        });
    }
}
