<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Phema\SqlText;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

/*
 * One byte read otherwise than the server does is enough to get out of an
 * expression. So every byte is put wherever the reader decides something, and
 * whatever it accepts has to stay one value on the server.
 */
$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv');

function runsMore(PDOStatement $statement): bool
{
    try {
        return $statement->nextRowset();
    } catch (PDOException) {
        return true;
    }
}

foreach ($plan->run as $engine) {
    it("accepts nothing that {$engine} reads as more than one value", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $pdo = DB::connection($database->connection)->getPdo();
            // Each ends a string, a comment or a name somewhere else if the byte is misread.
            $places = [
                "1 --%s), 8, (1\n", "1 --%s ((\n), 8, (1 --%s ))\n", "1 -- x%s), 8, (1\n", "1 %s-- x\n",
                "1 # x%s), 8, (1\n", '1 /%s), 8, (1 */', '1 /*%s), 8, (1 */', '1 /*%s*/), 8, (1 /* */', '1 /* %s), 8, (1 */',
                "%s'a\\'), 8, (''", "'a'%s'\\'), 8, ('", "'a%s'), 8, ('", "'\\%s'), 8, ('", "1%s'a\\'), 8, (''",
                '$%s$), 8, ($%s$', '$a%s$), 8, ($a%s$', '1%s$q$), 8, ($q$', "x%sE'\\'), 8, ('",
                '"a%s"), 8, (""', '`a%s`), 8, (``', '[a%s]), 8, ([1]', '1%s',
                'ARRAY[1%s], 8, (1', "(ARRAY['%s])'])[1]", '(ARRAY[1%s)])[1]',
            ];

            if ($engine === 'sqlsrv') {
                // A second statement needs no ";", and braces, "$" and numbers are read their own way.
                $places = [...$places,
                    "N'a%s'), 8, (''", "'a\\%s'), 8, ('", '[a]%s]), 8, ([1]', '1 /*%s* /*/), 8, (1 */', '1 /%s* ), 8, (1 */',
                    "1e%s-- ), 8, (1\n", "0x%s-- ), 8, (1\n", "1%s-- ), 8, (1\n", "\$%s-- ), 8, (1\n", '1 %s/*), 8, (1 */',
                    '1%s) select 2, (3', '1 %s select 2', "{%s'), 8, ('}", "'{fn %s'), 8, ('",
                ];
            }
            $characters = array_map(fn (int $code): string => (string) mb_chr($code, 'UTF-8'), [...range(0, 255), 0x1680, 0x2003, 0x2028, 0x3000, 0xFEFF]);
            $escaped = [];

            foreach ($places as $place) {
                foreach ($characters as $character) {
                    $expression = str_replace('%s', $character, $place);

                    if (SqlText::refusal($expression, $engine) !== null) {
                        continue;
                    }

                    try {
                        $statement = $pdo->query("select ({$expression}), 7");
                        $row = $statement === false ? null : $statement->fetch(PDO::FETCH_NUM);
                        // SQL Server runs a second statement without any ";". It may also fail,
                        // which is no less an escape than one that answers.
                        if ($engine === 'sqlsrv' && $statement !== false && runsMore($statement)) {
                            $row = null;
                        }
                    } catch (PDOException) {
                        // The server takes it for no SQL at all, so nothing runs.
                        continue;
                    }

                    if (! is_array($row) || count($row) !== 2 || ! in_array($row[1], [7, '7'], true)) {
                        $escaped[] = bin2hex($expression);
                    }
                }
            }

            expect($escaped)->toBe([]);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach ($plan->skip as $engine => $reason) {
    it("compares the reader with {$engine}")->skip($reason);
}
