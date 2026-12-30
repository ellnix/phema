<?php

declare(strict_types=1);

use Phema\Read\MySqlInspector;

// No server writes an unknown escape, so the method is given one directly.
it('stops at an escape no server was seen to write', function () {
    $read = new ReflectionMethod(MySqlInspector::class, 'sqlString');
    $inspector = new MySqlInspector;

    expect($read->invoke($inspector, "'a''b\\'c\\\\d\\te'"))->toBe("a'b'c\\d\te")
        ->and(fn () => $read->invoke($inspector, "'a\\qb'"))->toThrow(UnexpectedValueException::class, '[\\q]');
});
