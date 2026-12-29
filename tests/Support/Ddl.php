<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Database\Connection;
use PDO;
use PDOStatement;

/**
 * Runs a script of raw DDL, throwing for an error in any of its statements.
 */
final class Ddl
{
    public static function run(Connection $connection, string $script): void
    {
        $pdo = $connection->getPdo();

        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $pdo->exec($script);

            return;
        }

        // pdo_mysql's exec() swallows errors that follow a statement returning rows. Asking for each
        // result shows them, and only an emulated prepare takes several statements at once.
        $emulated = $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES);
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);

        try {
            $result = $pdo->query($script);

            while ($result instanceof PDOStatement && $result->nextRowset()) {
                // An error throws.
            }
        } finally {
            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, $emulated);
        }
    }
}
