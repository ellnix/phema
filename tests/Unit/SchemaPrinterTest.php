<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Phema\Dump\PhpLiteral;
use Phema\Dump\SchemaPrinter;
use Phema\Model\Problem;
use Phema\Translate\Call;
use Phema\Translate\Raw;
use Phema\Translate\TableCalls;
use Phema\Translate\Translation;
use Symfony\Component\Process\Process;

/**
 * @return array<string, array{string, Translation}>
 */
function printerCases(): array
{
    $long = str_repeat('long_', 30);

    return [
        'empty' => ['empty', new Translation([], [], [
            new Problem('view', null, 'report', 'The printer does not inspect this.'),
        ], ['table:ignored'], 2)],
        'posts' => ['posts', new Translation([
            new TableCalls('posts', [
                [new Call('bigIncrements', ['id'])],
                [new Call('unsignedBigInteger', ['user_id'])],
                [new Call('string', ['title', 255])],
                [new Call('dateTime', ['published_at', 0]), new Call('nullable', [])],
                [new Call('index', [['published_at'], 'posts_published_at_index'])],
                [
                    new Call('foreign', [['user_id'], 'posts_user_id_foreign']),
                    new Call('references', [['id']]),
                    new Call('on', ['users']),
                    new Call('onDelete', ['cascade']),
                ],
            ]),
        ], ['2024_01_01_000000_create_posts_table'], [], [], 0)],
        'raw' => ['raw', new Translation([
            new TableCalls('settings', [
                [new Call('string', ['key', 255])],
                [
                    new Call('text', ['value']),
                    new Call('nullable', []),
                    new Call('default', [new Raw("JSON_OBJECT('timezone', 'UTC')")]),
                ],
                [new Call('timestamp', ['created_at', 0]), new Call('default', [new Raw('CURRENT_TIMESTAMP(0)')])],
            ]),
        ], [], [], [], 0)],
        'multiple' => ['multiple', new Translation([
            new TableCalls('users', [
                [new Call('string', ['email', 255])],
            ]),
            new TableCalls('settings', [
                [
                    new Call('text', ['value']),
                    new Call('default', ["App\\Models\\User's default"]),
                    new Call('comment', ["first line\nsecond line"]),
                ],
                [new Call('timestamp', ['created_at', 0]), new Call('default', [new Raw('CURRENT_TIMESTAMP(0)')])],
            ]),
        ], ['2024_01_01_000000_create_users_table'], [], [], 0)],
        'long' => ['long', new Translation([
            new TableCalls('a_table_with_a_name_that_makes_the_create_line_deliberately_long_for_formatting', [
                [
                    new Call('string', [$long, 255]),
                    new Call('default', [$long]),
                    new Call('comment', [$long]),
                ],
            ]),
        ], ['2024_01_01_000000_create_a_table_with_a_migration_name_that_is_deliberately_long_for_formatting'], [], [], 0)],
    ];
}

it('matches golden files and prints valid PHP', function (string $name, Translation $translation) {
    $php = (new SchemaPrinter(new PhpLiteral))->print($translation);
    $expected = file_get_contents(__DIR__.'/../Fixtures/Printer/'.$name.'.txt');

    expect($php)->toBe($expected);

    $tokens = token_get_all($php, TOKEN_PARSE);
    expect($tokens)->not->toBeEmpty()
        ->and($php)->toEndWith("};\n");
})->with(printerCases());

it('passes the real Pint laravel preset', function () {
    $directory = sys_get_temp_dir().'/phema-printer-'.bin2hex(random_bytes(8));
    $files = new Filesystem;
    $files->makeDirectory($directory, 0755, true);
    $pint = dirname(__DIR__, 2).'/vendor/bin/pint';

    try {
        foreach (printerCases() as $name => [$fixture, $translation]) {
            $path = $directory.'/'.$fixture.'.php';
            $files->put($path, (new SchemaPrinter(new PhpLiteral))->print($translation));
            $process = new Process([$pint, '--test', '--preset', 'laravel', $path], $directory);
            $process->run();

            expect($process->isSuccessful())->toBeTrue(
                $name.":\n".$process->getOutput().$process->getErrorOutput(),
            );
        }
    } finally {
        $files->deleteDirectory($directory);
    }
});
