<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Phema\Read\TableListing;
use Phema\Tests\Support\Ddl;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

/*
 * The listing copies queries of Laravel's, so it has to report what Laravel
 * does. A Laravel release that reads differently fails here.
 */
$plan = Engines::only('pgsql');

if ($plan->run === []) {
    foreach ($plan->skip as $reason) {
        test('the table listing')->skip($reason);
    }

    return;
}

/**
 * @param  Closure(Connection, TestDatabase): void  $test
 * @param  array<string, mixed>  $settings
 */
function withListed(string $engine, string $ddl, Closure $test, array $settings = []): void
{
    $database = TestDatabase::fresh($engine, 'a', $settings);

    try {
        $connection = DB::connection($database->connection);
        Ddl::run($connection, $ddl);
        $test($connection, $database);
    } finally {
        $database->drop();
    }
}

/**
 * Compares every table of the current schema that Laravel can be asked about.
 *
 * @return int How many tables were compared.
 */
function expectListedAsLaravelDoes(Connection $connection): int
{
    $schema = $connection->getSchemaBuilder();
    $prefix = $connection->getTablePrefix();
    $listing = new TableListing($connection);
    $byName = fn (array $keys): array => collect($keys)->sortBy('name')->values()->all();
    $compared = 0;

    foreach ($schema->getTables($schema->getCurrentSchemaName()) as $table) {
        $name = substr($table['name'], strlen($prefix));

        // Laravel reads these as other names, and so does not report them.
        if (! str_starts_with($table['name'], $prefix) || strpbrk($name, ".'\\") !== false) {
            continue;
        }

        expect([$name, $listing->columns($name)])->toBe([$name, $schema->getColumns($name)])
            ->and([$name, $byName($listing->foreignKeys($name))])->toBe([$name, $byName($schema->getForeignKeys($name))]);
        $compared++;
    }

    return $compared;
}

foreach ($plan->run as $engine) {
    $fixtures = [
        ...glob(dirname(__DIR__)."/Fixtures/{$engine}/*.sql") ?: [],
        ...glob(dirname(__DIR__)."/Fixtures/{$engine}/problems/*.sql") ?: [],
    ];

    foreach ($fixtures as $fixture) {
        $name = basename(dirname($fixture)).'/'.basename($fixture);

        it("lists {$engine} {$name} as Laravel does", function () use ($engine, $fixture) {
            withListed($engine, (string) file_get_contents($fixture), function (Connection $connection): void {
                // Some fixtures hold no table at all.
                expect(expectListedAsLaravelDoes($connection))->toBeGreaterThanOrEqual(0);
            });
        });
    }
}

it('lists prefixed, quoted and composite PostgreSQL tables of the current schema only', function () {
    $ddl = <<<'SQL'
        create schema other;
        create table other."p_Pairs" (elsewhere int primary key);
        create table p_unrelated (id int);
        create table "p_Pairs" ("A" int, "b c" int, "select" text default 'x', primary key ("A", "b c"));
        create table p_folded (ID int, Name varchar(20) collate "C",
            total int generated always as (ID * 2) stored, "say ""hi""" int,
            constraint p_folded_pair foreign key (total, ID) references "p_Pairs" ("A", "b c"),
            constraint "p_folded second" foreign key (ID, total) references "p_Pairs" ("A", "b c") on delete cascade,
            constraint p_folded_other foreign key (ID) references other."p_Pairs" (elsewhere));
        comment on column p_folded.name is 'a comment';
        create table "p_ümlaut" (id serial primary key, again int references "p_ümlaut");
        create table p_events (id int, at date) partition by range (at);
        create table p_events_1 partition of p_events for values from ('2026-01-01') to ('2027-01-01');
        create table p_bare ();
        create table plain (id int);
        SQL;

    withListed('pgsql', $ddl, function (Connection $connection): void {
        expect(expectListedAsLaravelDoes($connection))->toBe(7);
    }, ['prefix' => 'p_', 'search_path' => 'public,other']);
});

it('sends as many queries for many PostgreSQL tables as for one, and none twice', function () {
    $queries = function (int $tables): array {
        $ddl = '';

        foreach (range(1, $tables) as $i) {
            $ddl .= "create table t{$i} (id serial primary key, up int references t1, name varchar(20) default 'x');";
        }

        $sent = [];

        withListed('pgsql', $ddl, function (Connection $connection, TestDatabase $database) use (&$sent): void {
            config(['phema.schema_file' => $path = sys_get_temp_dir().'/phema-'.bin2hex(random_bytes(6)).'.php']);
            $connection->enableQueryLog();

            try {
                expect(Artisan::call('phema:dump', ['--database' => $database->connection]))->toBe(0);
                $sent = array_column($connection->getQueryLog(), 'query');
            } finally {
                @unlink($path);
            }
        });

        return $sent;
    };

    $many = $queries(12);
    // Each method of the inspector sets and restores the session, which costs the same whatever the size.
    $catalog = array_filter($many, fn (string $query): bool => ! str_contains($query, 'set_config') && ! str_contains($query, 'current_setting('));

    expect($many)->toHaveCount(count($queries(1)))
        ->and(array_values(array_diff_key($catalog, array_unique($catalog))))->toBe([]);
});
