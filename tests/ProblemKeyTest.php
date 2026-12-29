<?php

declare(strict_types=1);

use Phema\Model\Problem;

it('names a part of a table after both', function () {
    expect((new Problem('index', 'posts', 'title_prefix', 'uses a prefix'))->key())
        ->toBe('index:posts.title_prefix');
});

it('names anything outside a table on its own', function () {
    expect((new Problem('view', null, 'report', 'views are not supported'))->key())
        ->toBe('view:report');
});

it('keeps the names that tell unnamed things apart', function (string $kind, string $name, string $key) {
    expect((new Problem($kind, 'posts', $name, 'not supported'))->key())->toBe($key);
})->with([
    'an unnamed foreign key' => ['foreign', 'user_id>users.id', 'foreign:posts.user_id>users.id'],
    'an unnamed check' => ['check', '1', 'check:posts.1'],
    'an exact duplicate' => ['foreign', 'user_id>users.id#2', 'foreign:posts.user_id>users.id#2'],
]);
