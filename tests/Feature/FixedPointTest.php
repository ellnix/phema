<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Phema\Read\SchemaReader;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\FakeInspector;
use Phema\Tests\Support\Make;
use Phema\Tests\Support\Printed;
use Phema\Tests\Support\SpellingTypeMap;
use Phema\Tests\Support\TestDatabase;
use Phema\Translate\Ignore;
use Phema\Translate\Translation;
use Phema\Translate\Translator;

/**
 * Stands in for a dump while no engine has an inspector: the primary keys as
 * Laravel reports them, under the name the contract gives them.
 *
 * @param  list<string>  $ignore
 */
function standInDump(Connection $connection, array $ignore): Translation
{
    $indexes = [];

    foreach ($connection->getSchemaBuilder()->getTables() as $table) {
        foreach ($connection->getSchemaBuilder()->getIndexes($table['name']) as $index) {
            if ($index['primary']) {
                $indexes[$table['name']] = [Make::index('primary', $index['columns'], 'primary')];
            }
        }
    }

    $database = (new SchemaReader)->read($connection, new FakeInspector(indexes: $indexes), 'migrations');

    return (new Translator)->translate($database, new SpellingTypeMap, new Ignore($ignore), $connection->getDriverName());
}

/**
 * Stands in for the loader, which is not built yet.
 */
function standInLoad(Connection $connection, Translation $translation): void
{
    foreach ($translation->tables as $table) {
        $connection->getSchemaBuilder()->create($table->name, function (Blueprint $blueprint) use ($table): void {
            foreach ($table->lines as $line) {
                $target = $blueprint;

                foreach ($line as $call) {
                    if ($call->method !== 'facts') {
                        $target = $target->{$call->method}(...$call->arguments);
                    }
                }
            }
        });
    }
}

/**
 * Dumps A, loads it into an empty B and dumps B.
 *
 * @param  list<string>  $ignore
 */
function expectFixedPoint(string $engine, string $ddl, array $ignore): Translation
{
    $databases = [];

    try {
        $a = $databases[] = TestDatabase::fresh($engine, 'a');
        $b = $databases[] = TestDatabase::fresh($engine, 'b');

        foreach (explode(';', $ddl) as $statement) {
            DB::connection($a->connection)->statement($statement);
        }

        $first = standInDump(DB::connection($a->connection), $ignore);
        standInLoad(DB::connection($b->connection), $first);
        $second = standInDump(DB::connection($b->connection), $ignore);

        expect($first->problems)->toBe([])
            ->and($second->problems)->toBe([])
            ->and(Printed::tables($second))->toBe(Printed::tables($first));

        return $first;
    } finally {
        TestDatabase::dropAll($databases);
    }
}

foreach (Engines::only('pgsql')->run as $engine) {
    it('is stable for a primary key with a name of its own, which index patterns do not match', function () use ($engine) {
        $dump = expectFixedPoint(
            $engine,
            'create table posts (id integer not null, constraint custom_pkey primary key (id))',
            ['index:*_pkey', 'index:*'],
        );

        expect(Printed::tables($dump)['posts'])->toBe(["integer('id')", "primary(['id'])"]);
    });
}

foreach (Engines::only('sqlite')->run as $engine) {
    it('is stable once both of two unnamed keys that share a key are dealt with', function () use ($engine) {
        $ddl = 'create table users (id integer not null primary key);'
            .'create table posts (user_id integer not null, foreign key (user_id) references users (id) on delete cascade,'
            .' foreign key (user_id) references users (id) on delete set null)';

        $dump = expectFixedPoint($engine, $ddl, ['foreign:posts.user_id>users.id#2']);

        expect($dump->leftOut)->toBe(['foreign:posts.user_id>users.id#2']);
    });
}
