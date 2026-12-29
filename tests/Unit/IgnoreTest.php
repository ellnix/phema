<?php

declare(strict_types=1);

use Phema\Model\Database;
use Phema\Model\Index;
use Phema\Model\Problem;
use Phema\Model\Table;
use Phema\Tests\Support\Make;
use Phema\Tests\Support\Printed;
use Phema\Tests\Support\SpellingTypeMap;
use Phema\Translate\Ignore;
use Phema\Translate\Translation;
use Phema\Translate\Translator;

/**
 * @param  list<Table>  $tables
 * @param  list<string>  $patterns
 * @param  list<Problem>  $problems
 */
function ignoring(array $patterns, array $tables, string $driver = 'sqlite', array $problems = [], ?SpellingTypeMap $types = null): Translation
{
    return (new Translator)->translate(new Database($tables, [], $problems, 0), $types ?? new SpellingTypeMap, new Ignore($patterns), $driver);
}

/**
 * users(id, name) and posts(id, user_id, title) with a key from posts to users.
 *
 * @return list<Table>
 */
function blog(): array
{
    return [
        Make::table('users',
            columns: [Make::column('id', 'bigIncrements', autoIncrement: true), Make::column('name', 'string')],
            indexes: [Make::index('primary', ['id'], 'primary')],
        ),
        Make::table('posts',
            columns: [
                Make::column('id', 'bigIncrements', autoIncrement: true),
                Make::column('user_id', 'bigInteger'),
                Make::column('title', 'string'),
            ],
            indexes: [
                Make::index('primary', ['id'], 'primary'),
                Make::index('posts_title_index', ['title']),
                Make::index('posts_user_id_index', ['user_id']),
            ],
            foreignKeys: [Make::foreignKey()],
        ),
    ];
}

it('matches keys as Str::is does', function () {
    $ignore = new Ignore(['view:report_*', 'table:pulse']);

    expect($ignore->matches('view:report_monthly'))->toBeTrue()
        ->and($ignore->matches('table:pulse'))->toBeTrue()
        ->and($ignore->matches('table:pulse_values'))->toBeFalse()
        ->and($ignore->matches('view:Report_monthly'))->toBeFalse()
        ->and((new Ignore([]))->matches('table:pulse'))->toBeFalse();
});

it('leaves out only the named part of the model', function (string $key, string $table, string $line) {
    // MySQL, where no column changes its method because of a key.
    $expected = Printed::tables(ignoring([], blog(), 'mysql'));
    expect($expected[$table])->toContain($line);
    $expected[$table] = array_values(array_diff($expected[$table], [$line]));

    $translation = ignoring([$key], blog(), 'mysql');

    expect($translation->leftOut)->toBe([$key])
        ->and($translation->problems)->toBe([])
        ->and(Printed::tables($translation))->toBe($expected);
})->with([
    'a column' => ['column:users.name', 'users', "string('name')"],
    'an index' => ['index:posts.posts_title_index', 'posts', "index(['title'], 'posts_title_index')"],
    'a foreign key' => ['foreign:posts.posts_user_id_foreign', 'posts', "foreign(['user_id'], 'posts_user_id_foreign').references(['id']).on('users')"],
]);

it('leaves out a whole table with its parts and lists only the table', function () {
    $problems = [
        new Problem('column', 'posts', 'title', 'x'),
        new Problem('partition', null, 'posts', 'x'),
        new Problem('table', null, 'posts', 'x'),
        new Problem('function', null, 'posts', 'x'),
    ];

    $translation = ignoring(['table:posts', 'column:posts.title'], blog(), problems: $problems);

    expect(array_keys(Printed::tables($translation)))->toBe(['users'])
        ->and(Printed::problems($translation))->toBe(['function:posts'])
        ->and($translation->leftOut)->toBe(['table:posts']);
});

it('lists an ignored table that exists only as a problem', function () {
    $translation = ignoring(['table:events'], [], problems: [new Problem('partition', null, 'events', 'x')]);

    expect($translation->problems)->toBe([])
        ->and($translation->leftOut)->toBe(['table:events']);
});

it('keeps the table when only its partitioning is ignored', function () {
    $translation = ignoring(['partition:users'], blog(), problems: [new Problem('partition', null, 'users', 'x')]);

    expect(array_keys(Printed::tables($translation)))->toBe(['posts', 'users'])
        ->and($translation->problems)->toBe([])
        ->and($translation->leftOut)->toBe(['partition:users']);
});

it('leaves out problems of every kind by their key', function (string $kind, ?string $table) {
    $problem = new Problem($kind, $table, 'thing', 'x');
    $other = new Problem($kind, $table, 'other', 'x');

    $translation = ignoring([$problem->key()], [], problems: [$problem, $other]);

    expect(Printed::problems($translation))->toBe([$other->key()])
        ->and($translation->leftOut)->toBe([$problem->key()]);
})->with([
    ['table', null], ['primary', null], ['column', 'posts'], ['index', 'posts'], ['foreign', 'posts'], ['check', 'posts'],
    ['option', 'posts'], ['partition', null], ['trigger', 'posts'], ['view', null], ['function', null],
    ['procedure', null], ['sequence', null], ['type', null], ['event', null],
]);

it('takes wildcards over several objects and sorts what it left out', function () {
    $problems = [new Problem('view', null, 'report_b', 'x'), new Problem('view', null, 'report_a', 'x')];

    $translation = ignoring(['view:report_*', 'index:posts.*_index'], blog(), problems: $problems);

    expect($translation->problems)->toBe([])
        ->and($translation->leftOut)->toBe([
            'index:posts.posts_title_index', 'index:posts.posts_user_id_index', 'view:report_a', 'view:report_b',
        ]);
});

it('reports a table that ignore left without columns', function () {
    $table = Make::table(columns: [Make::column('a', 'integer')]);

    expect(Printed::problems(ignoring(['column:posts.a'], [$table])))->toBe(['table:posts'])
        ->and(ignoring(['column:posts.a', 'table:posts'], [$table])->problems)->toBe([]);
});

it('finds an ignored column whose name is doubled in the expression', function (string $name, string $expression) {
    $table = Make::table(columns: [Make::column($name, 'integer'), Make::column('x', 'integer', generated: $expression)]);

    expect(Printed::problems(ignoring(["column:posts.{$name}"], [$table])))->toBe(['column:posts.x']);
})->with([
    ['a"b', '"a""b" + 1'],
    ['a`b', '`a``b` + 1'],
    ['a]b', '[a]]b] + 1'],
]);

it('reports on MySQL and MariaDB a key whose target has no index left that starts with its columns', function (string $driver) {
    $users = Make::table('users', [Make::column('id', 'bigInteger')], [Make::index('users_id', ['id'])]);
    $tables = [$users, blog()[1]];

    expect(Printed::problems(ignoring(['index:users.users_id'], $tables, $driver)))
        ->toBe(['foreign:posts.posts_user_id_foreign']);
})->with(['mysql', 'mariadb']);

it('does not count a deferrable unique index as the target of a key', function () {
    $users = Make::table('users',
        columns: [Make::column('id', 'bigInteger')],
        indexes: [Make::index('primary', ['id'], 'primary'), Make::index('users_later', ['id'], 'unique', deferrable: 'immediate')],
    );

    expect(Printed::problems(ignoring(['primary:users'], [$users, blog()[1]], 'pgsql')))
        ->toBe(['foreign:posts.posts_user_id_foreign']);
});

it('reports an index or primary key that uses an ignored column', function () {
    $table = Make::table(
        columns: [Make::column('a', 'integer'), Make::column('b', 'integer')],
        indexes: [Make::index('primary', ['a', 'b'], 'primary'), Make::index('posts_b', ['b'])],
    );

    $translation = ignoring(['column:posts.b'], [$table]);

    expect(Printed::problems($translation))->toBe(['index:posts.posts_b', 'primary:posts'])
        ->and(Printed::tables($translation)['posts'])->toBe(["integer('a')"])
        ->and(ignoring(['column:posts.b', 'index:*', 'primary:posts'], [$table])->problems)->toBe([]);
});

it('reports a foreign key that lost a column, its table or its target', function (string $pattern) {
    // MySQL's own index rule must not add a second problem to the same key.
    $translation = ignoring([$pattern, 'index:posts.posts_user_id_index'], blog(), 'mysql');
    $foreign = array_values(array_filter(Printed::problems($translation), fn (string $key): bool => str_starts_with($key, 'foreign:')));

    expect($foreign)->toBe(['foreign:posts.posts_user_id_foreign'])
        ->and(implode(Printed::tables($translation)['posts']))->not->toContain('foreign(');
})->with(['column:posts.user_id', 'table:users', 'column:users.id']);

it('reports a foreign key whose target lost its unique or primary key', function (string $driver) {
    $translation = ignoring(['primary:users', 'column:users.id', 'column:posts.id', 'primary:posts'], blog(), $driver);

    expect(Printed::problems($translation))->toContain('foreign:posts.posts_user_id_foreign');

    $keyOnly = ignoring(['primary:users'], [
        Make::table('users', [Make::column('id', 'bigInteger')], [Make::index('primary', ['id'], 'primary')]),
        blog()[1],
    ], $driver);

    expect(Printed::problems($keyOnly))->toBe(['foreign:posts.posts_user_id_foreign']);
})->with(['sqlite', 'mysql', 'pgsql', 'sqlsrv']);

it('accepts another unique index over the same columns, in any order', function () {
    $users = Make::table('users',
        columns: [Make::column('a', 'integer'), Make::column('b', 'integer')],
        indexes: [Make::index('primary', ['a', 'b'], 'primary'), Make::index('users_b_a', ['b', 'a'], 'unique')],
    );
    $posts = Make::table('posts',
        columns: [Make::column('a', 'integer'), Make::column('b', 'integer')],
        foreignKeys: [Make::foreignKey('f', ['a', 'b'], 'users', ['b', 'a'])],
    );

    expect(ignoring(['primary:users'], [$users, $posts], 'pgsql')->problems)->toBe([]);
});

it('copies a key to a column that never was unique, except where no engine could hold one', function () {
    $users = Make::table('users', [Make::column('id', 'bigInteger')], [Make::index('users_id', ['id'])]);
    $tables = [$users, blog()[1]];

    expect(ignoring([], $tables, 'sqlite')->problems)->toBe([])
        ->and(ignoring([], $tables, 'mysql')->problems)->toBe([])
        ->and(Printed::problems(ignoring([], $tables, 'pgsql')))->toBe(['foreign:posts.posts_user_id_foreign']);
});

it('reports on MySQL and MariaDB a foreign key left without an index', function (string $driver) {
    $pattern = ['index:posts.posts_user_id_index'];

    expect(Printed::problems(ignoring($pattern, blog(), $driver)))->toBe(['foreign:posts.posts_user_id_foreign'])
        ->and(ignoring([], blog(), $driver)->problems)->toBe([])
        ->and(ignoring($pattern, blog(), 'pgsql')->problems)->toBe([]);
})->with(['mysql', 'mariadb']);

it('counts an index only when it starts with the columns of the key', function (Index $index, array $problems) {
    $posts = Make::table('posts',
        columns: [Make::column('user_id', 'bigInteger'), Make::column('title', 'string')],
        indexes: [$index],
        foreignKeys: [Make::foreignKey()],
    );

    expect(Printed::problems(ignoring([], [$posts, blog()[0]], 'mysql')))->toBe($problems);
})->with([
    'leading' => [Make::index('i', ['user_id', 'title']), []],
    'the primary key' => [Make::index('i', ['user_id'], 'primary'), []],
    'second' => [Make::index('i', ['title', 'user_id']), ['foreign:posts.posts_user_id_foreign']],
    'fulltext' => [Make::index('i', ['user_id'], 'fulltext'), ['foreign:posts.posts_user_id_foreign']],
]);

it('reports an auto-increment column whose key is ignored', function () {
    $types = new SpellingTypeMap;

    $translation = ignoring(['primary:users'], [blog()[0]], types: $types);

    expect(Printed::problems($translation))->toBe(['column:users.id'])
        ->and($types->asked)->not->toHaveKey('users.id')
        ->and($types->asked['users.name']->indexes)->toBe([])
        ->and(ignoring(['primary:users', 'column:users.id'], [blog()[0]])->problems)->toBe([]);
});

it('reports an expression that mentions an ignored column', function (string $expression, bool $isDefault, bool $mentions) {
    $computed = $isDefault
        ? Make::column('x', 'integer', default: $expression, defaultIsExpression: true)
        : Make::column('x', 'integer', generated: $expression);
    $table = Make::table(columns: [Make::column('price', 'integer'), $computed]);

    expect(Printed::problems(ignoring(['column:posts.price'], [$table])))->toBe($mentions ? ['column:posts.x'] : []);
})->with([
    'generated' => ['`price` * 2', false, true],
    'in other case' => ['(PRICE + 1)', false, true],
    'a default' => ['abs("price")', true, true],
    'a longer name' => ['unit_price * prices', false, false],
]);

it('does not read a literal default as a mention', function () {
    $table = Make::table(columns: [Make::column('price', 'integer'), Make::column('x', 'string', default: 'price')]);

    expect(ignoring(['column:posts.price'], [$table])->problems)->toBe([]);
});

it('names unnamed foreign keys on the same column alike in either read order', function (bool $reversed) {
    $keys = [Make::foreignKey(null, onDelete: 'set null'), Make::foreignKey(null, onDelete: 'cascade')];
    $posts = Make::table('posts', [Make::column('user_id', 'bigInteger')], [], $reversed ? array_reverse($keys) : $keys);
    $tables = [$posts, blog()[0]];
    $key = "foreign(['user_id']).references(['id']).on('users')";

    expect(Printed::tables(ignoring([], $tables))['posts'])
        ->toBe(["unsignedBigInteger('user_id')", "{$key}.onDelete('cascade')", "{$key}.onDelete('set null')"]);

    $second = ignoring(['foreign:posts.user_id>users.id#2'], $tables);

    expect($second->problems)->toBe([])
        ->and(Printed::tables($second)['posts'])->toBe(["unsignedBigInteger('user_id')", "{$key}.onDelete('cascade')"])
        ->and($second->leftOut)->toBe(['foreign:posts.user_id>users.id#2']);
})->with([false, true]);

it('keeps the number of a duplicate key when the one before it is ignored', function () {
    $posts = Make::table('posts',
        columns: [Make::column('user_id', 'bigInteger')],
        foreignKeys: [Make::foreignKey(null), Make::foreignKey(null)],
    );

    $translation = ignoring(['foreign:posts.user_id>users.id'], [$posts]);

    expect(Printed::problems($translation))->toBe(['foreign:posts.user_id>users.id#2']);
});

it('reports the key that would take an ignored name in the next dump', function () {
    $keys = [Make::foreignKey(null, onDelete: 'set null'), Make::foreignKey(null, onDelete: 'cascade')];
    $tables = [Make::table('posts', [Make::column('user_id', 'bigInteger')], [], $keys), blog()[0]];

    $one = ignoring(['foreign:posts.user_id>users.id'], $tables);
    $both = ignoring(['foreign:posts.user_id>users.id', 'foreign:posts.user_id>users.id#2'], $tables);

    expect(Printed::problems($one))->toBe(['foreign:posts.user_id>users.id#2'])
        ->and($one->problems[0]->reason)->toContain('in the next dump')
        ->and($both->problems)->toBe([])
        ->and(Printed::tables($both)['posts'])->toBe(["bigInteger('user_id')"]);
});

it('names a composite unnamed key with its columns joined by commas', function () {
    $posts = Make::table('posts',
        columns: [Make::column('a', 'integer'), Make::column('b', 'integer')],
        foreignKeys: [Make::foreignKey(null, ['a', 'b'], 'users', ['x', 'y'])],
    );

    expect(Printed::problems(ignoring([], [$posts])))->toBe(['foreign:posts.a,b>users.x,y']);
});

it('drops problems about an ignored table, its primary key included', function () {
    $translation = ignoring(['table:posts'], [], problems: [new Problem('primary', null, 'posts', 'x')]);

    expect($translation->problems)->toBe([])
        ->and($translation->leftOut)->toBe(['table:posts']);
});

it('does not match a primary key with index patterns', function () {
    $table = Make::table(
        columns: [Make::column('id', 'integer'), Make::column('a', 'integer')],
        indexes: [Make::index('primary', ['id'], 'primary'), Make::index('primary', ['a'])],
    );

    // PostgreSQL can have an index that is really called "primary".
    expect(Printed::tables(ignoring(['index:posts.primary'], [$table], 'pgsql'))['posts'])
        ->toBe(["integer('id')", "integer('a')", "primary(['id'])"])
        ->and(Printed::tables(ignoring(['primary:posts'], [$table], 'pgsql'))['posts'])
        ->toBe(["integer('id')", "integer('a')", "index(['a'], 'primary')"])
        ->and(ignoring(['index:*'], [$table], 'pgsql')->leftOut)->toBe(['index:posts.primary']);
});
