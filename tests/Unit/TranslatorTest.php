<?php

declare(strict_types=1);

use Phema\Model\Column;
use Phema\Model\Database;
use Phema\Model\ForeignKey;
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
 * @param  list<Problem>  $problems
 */
function translated(array $tables, string $driver = 'sqlite', array $problems = [], ?Translator $translator = null): Translation
{
    return ($translator ?? new Translator)->translate(
        new Database($tables, [], $problems, 0), new SpellingTypeMap, new Ignore([]), $driver,
    );
}

/**
 * A table whose "id" is its primary key.
 *
 * @param  list<Column>  $columns  Besides "id".
 * @param  list<ForeignKey>  $foreignKeys
 */
function keyed(string $name, string $id = 'bigIncrements', array $columns = [], array $foreignKeys = []): Table
{
    return Make::table(
        name: $name,
        columns: [Make::column('id', $id, autoIncrement: str_ends_with(strtolower($id), 'increments')), ...$columns],
        indexes: [Make::index('primary', ['id'], 'primary')],
        foreignKeys: $foreignKeys,
    );
}

it('orders tables, indexes and foreign keys by name and keeps the columns in place', function () {
    $columns = [Make::column('b', 'integer'), Make::column('a', 'integer')];
    $indexes = [
        Make::index('z_index', ['a']),
        Make::index('a_unique', ['b'], 'unique'),
        Make::index('primary', ['b', 'a'], 'primary'),
    ];
    $keys = [
        Make::foreignKey('z_foreign', ['a'], 'users', ['id']),
        Make::foreignKey('a_foreign', ['b'], 'users', ['id']),
    ];

    $forward = translated([Make::table('posts', $columns, $indexes, $keys), keyed('users'), keyed('Users_b')], 'mysql');
    $backward = translated([keyed('Users_b'), keyed('users'), Make::table('posts', $columns, array_reverse($indexes), array_reverse($keys))], 'mysql');

    expect(Printed::tables($forward))->toBe(Printed::tables($backward))
        ->and(array_keys(Printed::tables($forward)))->toBe(['Users_b', 'posts', 'users'])
        ->and(Printed::tables($forward)['posts'])->toBe([
            "integer('b')",
            "integer('a')",
            "primary(['b','a'])",
            "unique(['b'], 'a_unique')",
            "index(['a'], 'z_index')",
            "foreign(['b'], 'a_foreign').references(['id']).on('users')",
            "foreign(['a'], 'z_foreign').references(['id']).on('users')",
        ]);
});

it('writes every option of indexes, keys and tables', function () {
    $table = Make::table(
        columns: [Make::column('a', 'string'), Make::column('p', 'geometry'), Make::column('v', 'vector')],
        indexes: [
            Make::index('a_full', ['a'], 'fulltext', language: 'german'),
            Make::index('b_unique', ['a'], 'unique', algorithm: 'hash', nullsNotDistinct: true, deferrable: 'deferred'),
            Make::index('c_spatial', ['p'], 'spatial'),
            Make::index('d_vector', ['v'], 'vector'),
            Make::index('primary', ['a'], 'primary', algorithm: 'btree'),
        ],
        foreignKeys: [Make::foreignKey('f', ['a'], 'users', ['id'], 'cascade', 'set null', 'immediate', true)],
        comment: 'Posts',
        engine: 'InnoDB',
        collation: 'latin1_swedish_ci',
    );

    expect(Printed::tables(translated([$table, keyed('users')], 'mysql'))['posts'])->toBe([
        "engine('InnoDB')",
        "charset('latin1')",
        "collation('latin1_swedish_ci')",
        "comment('Posts')",
        "string('a')",
        "geometry('p')",
        "vector('v')",
        "primary(['a'], null, 'btree')",
        "fullText(['a'], 'a_full').language('german')",
        "unique(['a'], 'b_unique', 'hash').nullsNotDistinct().deferrable().initiallyImmediate(false)",
        "spatialIndex(['p'], 'c_spatial')",
        "vectorIndex('v', 'd_vector')",
        "foreign(['a'], 'f').references(['id']).on('users').onDelete('set null').onUpdate('cascade').deferrable().initiallyImmediate(true).notValid()",
    ]);
});

it('takes the whole name as the charset of a collation without underscore', function () {
    expect(Printed::tables(translated([Make::table(columns: [Make::column('a', 'string')], collation: 'binary')]))['posts'])
        ->toBe(["charset('binary')", "collation('binary')", "string('a')"]);
});

it('leaves a foreign key without a name unnamed', function () {
    $posts = Make::table(
        columns: [Make::column('user_id', 'bigInteger')],
        foreignKeys: [Make::foreignKey(null)],
    );

    expect(Printed::tables(translated([$posts, keyed('users')]))['posts'])
        ->toContain("foreign(['user_id']).references(['id']).on('users')");
});

/**
 * a_photos -> b_profiles -> c_users, named so that one pass in file order does
 * not reach the end of the chain.
 *
 * @return list<Table>
 */
function chainOfKeys(string $userKey): array
{
    return [
        Make::table('a_photos',
            columns: [Make::column('profile_id', 'bigInteger')],
            foreignKeys: [Make::foreignKey('f1', ['profile_id'], 'b_profiles', ['user_id'])],
        ),
        Make::table('b_profiles',
            columns: [Make::column('user_id', 'bigInteger')],
            indexes: [Make::index('p', ['user_id'], 'primary')],
            foreignKeys: [Make::foreignKey('f2', ['user_id'], 'c_users', ['id'])],
        ),
        keyed('c_users', $userKey),
    ];
}

it('makes a referencing column unsigned through any number of keys', function (string $driver) {
    $tables = Printed::tables(translated(chainOfKeys('bigIncrements'), $driver));

    expect($tables['a_photos'][0])->toBe("unsignedBigInteger('profile_id')")
        ->and($tables['b_profiles'][0])->toBe("unsignedBigInteger('user_id')");
})->with(['sqlite', 'pgsql', 'sqlsrv']);

it('keeps the reported signedness on MySQL and MariaDB', function (string $driver) {
    $tables = Printed::tables(translated(chainOfKeys('bigIncrements'), $driver));

    expect($tables['a_photos'][0])->toBe("bigInteger('profile_id')");
})->with(['mysql', 'mariadb']);

it('does not switch columns that reference a signed column', function () {
    $tables = Printed::tables(translated(chainOfKeys('bigInteger'), 'pgsql'));

    expect($tables['a_photos'][0])->toBe("bigInteger('profile_id')")
        ->and($tables['b_profiles'][0])->toBe("bigInteger('user_id')");
});

it('ends on a cycle of keys, switched only if something in it is unsigned', function (string $extra, string $expected) {
    $a = Make::table('a',
        columns: [Make::column('id', 'bigInteger'), Make::column('b_id', 'bigInteger')],
        indexes: [Make::index('primary', ['id'], 'primary')],
        foreignKeys: [Make::foreignKey('f1', ['b_id'], 'b', ['id'])],
    );
    $b = Make::table('b',
        columns: [Make::column('id', 'bigInteger'), Make::column('a_id', 'bigInteger'), Make::column('extra', $extra)],
        indexes: [Make::index('primary', ['id'], 'primary'), Make::index('b_extra', ['extra'], 'unique')],
        foreignKeys: [Make::foreignKey('f2', ['a_id'], 'a', ['b_id']), Make::foreignKey('f3', ['id'], 'b', ['extra'])],
    );
    $a = Make::table('a', $a->columns, [...$a->indexes, Make::index('a_b', ['b_id'], 'unique')], $a->foreignKeys);

    // a.b_id -> b.id -> b.extra, and b.a_id -> a.b_id.
    $tables = Printed::tables(translated([$a, $b], 'pgsql'));

    expect($tables['a'][1])->toBe("{$expected}('b_id')")
        ->and($tables['b'][1])->toBe("{$expected}('a_id')");
})->with([
    'nothing unsigned' => ['bigInteger', 'bigInteger'],
    'an unsigned column' => ['unsignedBigInteger', 'unsignedBigInteger'],
]);

it('prints no primary() line beside a lone auto-increment column', function (string $type) {
    $table = Make::table(
        columns: [Make::column('id', $type, autoIncrement: true)],
        indexes: [Make::index('primary', ['id'], 'primary')],
    );

    expect(Printed::tables(translated([$table]))['posts'])->toHaveCount(1);
})->with(['bigIncrements', 'increments', 'integer']);

it('prints primary() for a composite key and for a column that does not count', function (Table $table, string $line) {
    expect(Printed::tables(translated([$table]))['posts'])->toContain($line);
})->with([
    'composite' => [
        Make::table(
            columns: [Make::column('id', 'integer', autoIncrement: true), Make::column('n', 'integer')],
            indexes: [Make::index('primary', ['id', 'n'], 'primary')],
        ),
        "primary(['id','n'])",
    ],
    'plain' => [
        Make::table(columns: [Make::column('id', 'integer')], indexes: [Make::index('primary', ['id'], 'primary')]),
        "primary(['id'])",
    ],
    'identity without autoIncrement()' => [
        Make::table(
            columns: [Make::column('id', 'integer', identity: 'always')],
            indexes: [Make::index('primary', ['id'], 'primary')],
        ),
        "primary(['id'])",
    ],
]);

it('reports what the omitted primary() line would have carried', function () {
    $table = Make::table(
        columns: [Make::column('id', 'bigIncrements', autoIncrement: true)],
        indexes: [Make::index('primary', ['id'], 'primary', algorithm: 'hash')],
    );

    expect(Printed::problems(translated([$table], 'mysql')))->toBe(['primary:posts']);
});

it('reports index options the builder cannot set', function (Index $index) {
    $table = Make::table(columns: [Make::column('title', 'string'), Make::column('body', 'string')], indexes: [$index]);
    $translation = translated([$table]);

    expect(Printed::problems($translation))->toBe([$index->kind === 'primary' ? 'primary:posts' : "index:posts.{$index->name}"])
        ->and(Printed::tables($translation)['posts'])->toHaveCount(2);
})->with([
    'algorithm on spatial' => [Make::index(kind: 'spatial', algorithm: 'gist')],
    'algorithm on vector' => [Make::index(kind: 'vector', algorithm: 'ivfflat')],
    'language on a plain index' => [Make::index(language: 'german')],
    'nulls not distinct on a plain index' => [Make::index(nullsNotDistinct: true)],
    'a deferrable primary key' => [Make::index('primary', kind: 'primary', deferrable: 'deferred')],
    'vector over two columns' => [Make::index(kind: 'vector', columns: ['title', 'body'])],
    'a column that does not exist' => [Make::index(columns: ['missing'])],
]);

it('reports a method that the installed Laravel lacks', function () {
    // As Laravel before tsvector() and vectorIndex().
    $older = new class
    {
        public function string(): void {}

        public function index(): void {}
    };
    $table = Make::table(
        columns: [Make::column('title', 'string'), Make::column('words', 'tsvector')],
        indexes: [Make::index('posts_title_vector', ['title'], 'vector')],
    );

    $translation = translated([$table], translator: new Translator($older::class));

    expect(Printed::problems($translation))->toBe(['column:posts.words', 'index:posts.posts_title_vector'])
        ->and(Printed::tables($translation)['posts'])->toBe(["string('title')"])
        ->and(Printed::problems(translated([$table])))->toBe([]);
});

it('shows all problems together, in the same order whatever the input order', function () {
    $table = Make::table(
        columns: [Make::column('b', 'problem'), Make::column('a', 'problem')],
        indexes: [Make::index(columns: ['missing'])],
        foreignKeys: [Make::foreignKey(columns: ['a'], table: 'nowhere')],
    );
    $problems = [new Problem('view', null, 'report', 'views are not supported'), new Problem('check', 'posts', '1', 'checks are not supported')];
    $expected = [
        'check:posts.1', 'column:posts.a', 'column:posts.b',
        'foreign:posts.posts_user_id_foreign', 'index:posts.posts_title_index', 'view:report',
    ];

    expect(Printed::problems(translated([$table], problems: $problems)))->toBe($expected)
        ->and(Printed::problems(translated([$table], problems: array_reverse($problems))))->toBe($expected);
});

it('reports names that Laravel would read differently', function (Table $table, string $key) {
    expect(Printed::problems(translated([$table, keyed('users')])))->toBe([$key]);
})->with([
    'a table with a dot' => [Make::table('a.b'), 'table:a.b'],
    'a table with " as "' => [Make::table('a AS b'), 'table:a AS b'],
    'a column with a dot' => [Make::table(columns: [Make::column('a.b', 'string')]), 'column:posts.a.b'],
    'a column with " as "' => [Make::table(columns: [Make::column('a as b', 'string')]), 'column:posts.a as b'],
    'a column with a comma' => [Make::table(columns: [Make::column('a,b', 'string')]), 'column:posts.a,b'],
    'an index with a dot' => [Make::table(columns: [Make::column('title', 'string')], indexes: [Make::index('a.b')]), 'index:posts.a.b'],
    'a foreign key with " as "' => [
        Make::table(columns: [Make::column('user_id', 'bigInteger')], foreignKeys: [Make::foreignKey('a as b')]),
        'foreign:posts.a as b',
    ],
]);

it('allows a comma where Laravel does not split on it', function () {
    $table = Make::table('a,b', [Make::column('title', 'string')], [Make::index('x,y')]);

    expect(Printed::problems(translated([$table])))->toBe([]);
});

it('sorts migrations by the bytes of their names and hands on the count of unprefixed tables', function () {
    $database = new Database([], ['b', 'a_10', 'a_9', 'B'], [], 3);
    $translation = (new Translator)->translate($database, new SpellingTypeMap, new Ignore([]), 'sqlite');

    expect($translation->migrations)->toBe(['B', 'a_10', 'a_9', 'b'])
        ->and($translation->unprefixedTables)->toBe(3);
});

it('reports a table without columns', function () {
    expect(Printed::problems(translated([Make::table()], 'pgsql')))->toBe(['table:posts']);
});

it('writes an algorithm only where the grammar uses it', function (string $driver, Index $index, bool $allowed) {
    $table = Make::table(columns: [Make::column('a', 'string')], indexes: [$index]);
    $key = $index->kind === 'primary' ? 'primary:posts' : "index:posts.{$index->name}";

    expect(Printed::problems(translated([$table], $driver)))->toBe($allowed ? [] : [$key]);
})->with(function () {
    $primary = Make::index('primary', ['a'], 'primary', algorithm: 'btree');
    $unique = Make::index('i', ['a'], 'unique', algorithm: 'btree');
    $plain = Make::index('i', ['a'], algorithm: 'btree');
    $fulltext = Make::index('i', ['a'], 'fulltext', algorithm: 'btree');

    return [
        ['mysql', $primary, true], ['mysql', $unique, true], ['mysql', $plain, true], ['mysql', $fulltext, false],
        ['mariadb', $unique, true], ['mariadb', $fulltext, false],
        ['pgsql', $plain, true], ['pgsql', $primary, false], ['pgsql', $unique, false], ['pgsql', $fulltext, false],
        ['sqlite', $plain, false], ['sqlsrv', $plain, false],
    ];
});

it('reports a table that Laravel cannot read', function (string $name, string $driver, bool $reported) {
    $table = Make::table($name, [Make::column('a', 'string')]);

    expect(Printed::problems(translated([$table], $driver)))->toBe($reported ? ["table:{$name}"] : []);
})->with([
    ["we'ird", 'sqlite', true], ["we'ird", 'pgsql', true], ["we'ird", 'mysql', true],
    ['*', 'sqlite', true],
    ['back\slash', 'mysql', true], ['back\slash', 'mariadb', true], ['back\slash', 'pgsql', false],
]);

it('reports names that would be read as a JSON path or as every column', function (Table $table, string $key) {
    expect(Printed::problems(translated([$table, keyed('users')])))->toBe([$key]);
})->with([
    'a column with ->' => [Make::table(columns: [Make::column('a->b', 'string')]), 'column:posts.a->b'],
    'a column named *' => [Make::table(columns: [Make::column('*', 'string')]), 'column:posts.*'],
    'an index with ->' => [Make::table(columns: [Make::column('a', 'string')], indexes: [Make::index('a->b', ['a'])]), 'index:posts.a->b'],
    'an index named *' => [Make::table(columns: [Make::column('a', 'string')], indexes: [Make::index('*', ['a'])]), 'index:posts.*'],
    'a key with ->' => [
        Make::table(columns: [Make::column('user_id', 'bigInteger')], foreignKeys: [Make::foreignKey('a->b')]),
        'foreign:posts.a->b',
    ],
]);

it('allows -> in a table name', function () {
    expect(Printed::problems(translated([Make::table('a->b', [Make::column('a', 'string')])])))->toBe([]);
});

it('reports a counting column outside the primary key that the type map did not refuse', function () {
    $types = new SpellingTypeMap;
    $table = Make::table(columns: [Make::column('n', 'integer', autoIncrement: true)]);

    $translation = (new Translator)->translate(new Database([$table], [], [], 0), $types, new Ignore([]), 'sqlite');

    expect(Printed::problems($translation))->toBe(['column:posts.n'])
        ->and($translation->problems[0]->reason)->toContain('outside the primary key')
        ->and($types->asked)->toHaveKey('posts.n');
});

it('switches every integer method, taking the referenced column that belongs to each column', function (string $method) {
    $users = Make::table('users',
        columns: [Make::column('a', 'bigInteger'), Make::column('b', 'unsignedBigInteger')],
        indexes: [Make::index('u', ['a', 'b'], 'unique')],
    );
    $posts = Make::table('posts',
        columns: [Make::column('x', $method), Make::column('y', $method)],
        foreignKeys: [Make::foreignKey('f', ['x', 'y'], 'users', ['a', 'b'])],
    );

    expect(array_slice(Printed::tables(translated([$posts, $users], 'pgsql'))['posts'], 0, 2))
        ->toBe(["{$method}('x')", 'unsigned'.ucfirst($method)."('y')"]);
})->with(['tinyInteger', 'smallInteger', 'mediumInteger', 'integer', 'bigInteger']);

it('numbers unnamed keys alike in either read order when they differ only late in the order', function (ForeignKey $first, ForeignKey $second) {
    $posts = fn (ForeignKey $a, ForeignKey $b): Table => Make::table(
        columns: [Make::column('user_id', 'bigInteger')],
        foreignKeys: [$a, $b],
    );

    $forward = Printed::tables(translated([$posts($first, $second), keyed('users')]))['posts'];

    expect($forward)->toHaveCount(3)
        ->and(Printed::tables(translated([$posts($second, $first), keyed('users')]))['posts'])->toBe($forward);
})->with([
    'onUpdate' => [Make::foreignKey(null, onUpdate: 'cascade'), Make::foreignKey(null, onUpdate: 'set null')],
    'deferrable' => [Make::foreignKey(null, deferrable: 'deferred'), Make::foreignKey(null, deferrable: 'immediate')],
    'notValid' => [Make::foreignKey(null), Make::foreignKey(null, notValid: true)],
]);

/**
 * For every property of every model class: a database that differs in that
 * property alone. A new property fails the test until it is covered here.
 *
 * @return array<class-string, array<string, mixed>>
 */
function otherValues(): array
{
    return [
        Database::class => [
            'tables' => [],
            'migrations' => ['2024_01_01_000000_other'],
            'problems' => [new Problem('view', null, 'other', 'views are not supported')],
            'unprefixedTables' => 1,
        ],
        Table::class => [
            'name' => 'other',
            'columns' => [],
            'indexes' => [],
            'foreignKeys' => [],
            'comment' => 'other',
            'engine' => 'MyISAM',
            'collation' => 'latin1_bin',
        ],
        Column::class => [
            'name' => 'other',
            'type' => 'text',
            'nullable' => true,
            'default' => 'other',
            'defaultIsExpression' => true,
            'autoIncrement' => true,
            'identity' => 'always',
            'collation' => 'latin1_bin',
            'comment' => 'other',
            'generated' => '1 + 1',
            'stored' => true,
            'onUpdate' => 'CURRENT_TIMESTAMP',
            'invisible' => true,
            'srid' => 4326,
            'enum' => ['a'],
        ],
        Index::class => [
            'name' => 'other',
            'columns' => ['user_id'],
            'kind' => 'index',
            'algorithm' => 'hash',
            'language' => 'german',
            'nullsNotDistinct' => true,
            'deferrable' => 'deferred',
        ],
        ForeignKey::class => [
            'name' => 'other',
            'columns' => ['title'],
            'table' => 'others',
            'references' => ['other_id'],
            'onUpdate' => 'cascade',
            'onDelete' => 'cascade',
            'deferrable' => 'deferred',
            'notValid' => true,
        ],
    ];
}

/**
 * The model, or if it is of the class under test, a copy with one property changed.
 *
 * @template T of object
 *
 * @param  T  $model
 * @return T
 */
function altered(object $model, ?string $class, string $property, mixed $value): object
{
    return $model::class === $class
        ? new ($model::class)(...[...get_object_vars($model), $property => $value])
        : $model;
}

it('drops no model fact silently', function (string $class, string $property) {
    $column = Make::column('title', 'string');
    $index = Make::index(kind: 'unique');
    $key = Make::foreignKey();
    $users = keyed('users', columns: [Make::column('other_id', 'bigInteger')]);
    $others = keyed('others');
    $database = function (?string $changed = null, mixed $value = null) use ($property, $column, $index, $key, $users, $others): Database {
        $posts = new Table('posts',
            [altered($column, $changed, $property, $value), Make::column('user_id', 'bigInteger')],
            [altered($index, $changed, $property, $value)],
            [altered($key, $changed, $property, $value)],
            null, null, null,
        );

        return altered(new Database([altered($posts, $changed, $property, $value), $users, $others], [], [], 0), $changed, $property, $value);
    };
    $outcome = fn (Database $db): string => serialize((new Translator)->translate($db, new SpellingTypeMap, new Ignore([]), 'sqlite'));
    $values = otherValues()[$class];

    expect($values)->toHaveKey($property)
        ->and($outcome($database($class, $values[$property])))->not->toBe($outcome($database()));
})->with(function () {
    foreach (array_keys(otherValues()) as $class) {
        foreach ((new ReflectionClass($class))->getProperties() as $property) {
            yield class_basename($class).'::$'.$property->getName() => [$class, $property->getName()];
        }
    }
});
