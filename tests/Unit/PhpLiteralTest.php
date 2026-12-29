<?php

declare(strict_types=1);

use Phema\Dump\PhpLiteral;

it('exports scalar and list literals', function () {
    $literal = new PhpLiteral;

    expect($literal->export(null))->toBe('null')
        ->and($literal->export(true))->toBe('true')
        ->and($literal->export(false))->toBe('false')
        ->and($literal->export(42))->toBe('42')
        ->and($literal->export(PHP_INT_MAX))->toBe((string) PHP_INT_MAX)
        ->and($literal->export(PHP_INT_MIN))->toBe(var_export(PHP_INT_MIN, true))
        ->and($literal->export(1.5))->toBe('1.5')
        ->and($literal->export(1.0))->toBe('1.0')
        ->and($literal->export('9223372036854775808'))->toBe("'9223372036854775808'")
        ->and($literal->export(['id', 255, false]))->toBe("['id', 255, false]");
});

it('escapes quotes backslashes and dollar signs without changing their bytes', function (string $value) {
    $exported = (new PhpLiteral)->export($value);

    expect(eval("return {$exported};"))->toBe($value);
})->with([
    'single quote' => "it's quoted",
    'backslash' => 'App\\Models\\User',
    'dollar sign' => '$schema $table',
    'double quote' => 'say "hello"',
    'combined' => '\\$var = \'$value\';',
]);

it('uses double quoted escapes for control characters', function () {
    $value = "line 1\nline 2\r\n\tNUL:\0 ESC:\e DEL:\x7F";

    expect((new PhpLiteral)->export($value))
        ->toBe('"line 1\\nline 2\\r\\n\\tNUL:\\x00 ESC:\\x1B DEL:\\x7F"')
        ->and(eval('return '.(new PhpLiteral)->export($value).';'))->toBe($value);
});

it('escapes syntax characters in double quoted literals', function () {
    $value = "\$schema\n\"C:\\\\new\"";
    $exported = (new PhpLiteral)->export($value);

    expect(eval("return {$exported};"))->toBe($value);
});

it('evaluates many random byte strings back to exactly the same bytes', function () {
    $strings = [''];

    for ($index = 0; $index < 1000; $index++) {
        $strings[] = random_bytes(random_int(1, 128));
    }

    $literal = new PhpLiteral;
    $exported = array_map($literal->export(...), $strings);
    $roundTripped = eval('return ['.implode(',', $exported).'];');

    expect($roundTripped)->toBe($strings);
});
