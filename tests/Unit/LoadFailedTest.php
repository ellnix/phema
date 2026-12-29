<?php

declare(strict_types=1);

use Phema\Load\LoadFailed;

it('adds the PostgreSQL lock hint to a table failure', function () {
    $failure = LoadFailed::forTable('events', 'pgsql', new RuntimeException(
        'out of shared memory HINT: You might need to increase max_locks_per_transaction.'
    ));

    expect($failure->getMessage())->toContain('table [events]')
        ->toContain("Increase PostgreSQL's max_locks_per_transaction");
});
