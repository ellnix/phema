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

        if ($connection->getDriverName() === 'sqlsrv') {
            // "GO" on a line of its own ends a batch, as in SQL Server's tools, and
            // an error after the first statement shows only with its result.
            foreach (preg_split('/^\s*GO\s*$/mi', $script) ?: [] as $batch) {
                if (trim($batch) === '') {
                    continue;
                }

                // Prepared, as by default, a SET would be gone with its batch.
                $result = $pdo->prepare($batch, [PDO::SQLSRV_ATTR_DIRECT_QUERY => true]);
                $result->execute();

                while ($result->nextRowset()) {
                    // An error throws.
                }
            }

            return;
        }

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
