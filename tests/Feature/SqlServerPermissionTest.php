<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Phema\Model\Problem;
use Phema\Read\SchemaReader;
use Phema\Read\SqlServerInspector;
use Phema\Read\TableListing;
use Phema\Tests\Support\Ddl;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\SqlServer;
use Phema\Tests\Support\SqlServerCatalog;
use Phema\Tests\Support\TestDatabase;

/*
 * SQL Server answers a user who may not see something with less, not with an
 * error, so each kind of user either sees everything or is refused.
 */

$plan = Engines::only('sqlsrv');

if ($plan->run === []) {
    foreach ($plan->skip as $reason) {
        test('the SQL Server permission check')->skip($reason);
    }

    return;
}

/** For a user "reader"; servers before 2019 have no such permission. */
const SEES_CLASSIFICATIONS = "if cast(serverproperty('ProductMajorVersion') as int) >= 15 exec('grant view any sensitivity classification to reader')";

/**
 * Runs $test on a connection of a login of its own, whose user is "reader".
 * "$login" in $server stands for that login. What is denied to it at server
 * level goes with it.
 *
 * @param  Closure(Connection): void  $test
 */
function asReader(string $grants, Closure $test, string $server = ''): void
{
    SqlServer::withLogin(function (string $login, array $settings) use ($grants, $test, $server): void {
        if ($server !== '') {
            SqlServer::run(SqlServer::master(), str_replace('$login', "[{$login}]", $server));
        }

        SqlServerCatalog::with(<<<'SQL'
            create type dbo.code from nvarchar(5)
            GO
            create schema other
            GO
            create table migrations (id int identity primary key, migration nvarchar(255) not null, batch int not null)
            create table plain (id int primary key, a int default 5, b as (a + 1), c nvarchar(255) check (c in (N'x')))
            create table hidden (id int primary key, a int default 7, d dbo.code)
            SQL, function (Connection $connection, TestDatabase $database) use ($login, $settings, $grants, $test): void {
            Ddl::run($connection, "create user reader for login [{$login}]\nGO\n{$grants}");
            config(['database.connections.reader' => [...Engines::connectionConfig('sqlsrv', $database->name), ...$settings]]);

            try {
                $test(DB::connection('reader'));
            } finally {
                DB::purge('reader');
            }
        });
    });
}

it('reads everything for a user who may see it all', function (string $grants, string $server = '') {
    asReader($grants."\n".SEES_CLASSIFICATIONS, function (Connection $connection): void {
        $database = (new SchemaReader)->read($connection, new SqlServerInspector, 'migrations');
        $columns = [];

        foreach ($database->tables as $table) {
            foreach ($table->columns as $column) {
                $columns[$table->name][$column->name] = [$column->default, $column->generated, $column->enum];
            }
        }

        expect($columns['plain'])->toBe([
            'id' => [null, null, null],
            'a' => ['5', null, null],
            'b' => [null, '([a]+(1))', null],
            'c' => [null, null, ['x']],
        ])->and($columns['hidden']['a'])->toBe(['7', null, null]);
    }, $server);
})->with([
    'db_owner' => ['alter role db_owner add member reader'],
    'db_owner with a denial at server level' => ['alter role db_owner add member reader', 'deny view any definition to $login'],
    // An owner sees what is denied, so nothing is searched for.
    'db_owner with a denial' => ['alter role db_owner add member reader
        deny view definition on hidden to reader'],
    'VIEW DEFINITION on the database' => ['grant view definition to reader
        grant select on migrations to reader'],
    'VIEW DEFINITION through a role' => ['create role outer_role
        create role inner_role
        alter role outer_role add member inner_role
        alter role inner_role add member reader
        grant view definition to outer_role
        grant select on migrations to reader'],
    'a denial to a role the user is not in' => ['create role others
        grant view definition to reader
        grant select on migrations to reader
        deny view definition on hidden to others
        deny control on schema::other to others'],
    'a denial of another permission' => ['grant view definition to reader
        grant select on migrations to reader
        deny alter on hidden to reader
        deny insert on plain to public'],
]);

it('stops for a user who may not see everything', function (string $grants, string $server = '') {
    // With the right to see classifications, so that nothing else stops them.
    asReader($grants."\n".SEES_CLASSIFICATIONS, function (Connection $connection): void {
        foreach (['problems', 'indexes', 'columnFacts'] as $method) {
            expect(fn () => (new SqlServerInspector)->{$method}($connection))
                ->toThrow(RuntimeException::class, 'GRANT VIEW DEFINITION TO [reader]');
        }
    }, $server);
})->with([
    'no rights' => [''],
    'db_datareader' => ['alter role db_datareader add member reader'],
    'SELECT on one table' => ['grant select on plain to reader'],
    'db_ddladmin' => ['alter role db_ddladmin add member reader'],
    // The user cannot see this denial, and sees no table at all.
    'db_ddladmin with a denial at server level' => ['alter role db_ddladmin add member reader', 'deny view any definition to $login'],
    'VIEW DEFINITION with a denial at server level' => ['grant view definition to reader', 'deny view any definition to $login'],
    'a denial on a table' => ['grant view definition to reader
        deny view definition on hidden to reader'],
    'a denial of CONTROL on a table' => ['grant view definition to reader
        deny control on hidden to reader'],
    'a denial on a schema' => ['grant view definition to reader
        deny view definition on schema::other to reader'],
    'a denial on a type' => ['grant view definition to reader
        deny view definition on type::dbo.code to reader'],
    'a denial to public' => ['grant view definition to reader
        deny view definition on hidden to public'],
    'a denial to a role' => ['create role denied
        alter role denied add member reader
        grant view definition to reader
        deny view definition on hidden to denied'],
    'a denial to a role around the role' => ['create role outer_role
        create role inner_role
        alter role outer_role add member inner_role
        alter role inner_role add member reader
        grant view definition to reader
        deny view definition on hidden to outer_role'],
]);

it('keeps a column whose type the user may not see', function () {
    asReader('grant view definition to reader
        deny view definition on type::dbo.code to reader', function (Connection $connection): void {
        expect(array_column((new TableListing($connection))->columns('hidden'), 'name'))->toBe(['id', 'a', 'd']);
    });
});

it('stops a user who may not see sensitivity classifications, from SQL Server 2019', function (string $grants) {
    asReader($grants, function (Connection $connection): void {
        // Servers before 2019 have neither.
        if ((int) $connection->getServerVersion() < 15) {
            expect((new SqlServerInspector)->problems($connection))->toBeArray();

            return;
        }

        expect(fn () => (new SqlServerInspector)->problems($connection))->toThrow(RuntimeException::class, 'SENSITIVITY CLASSIFICATION');
    });
})->with([
    'VIEW DEFINITION alone' => ['grant view definition to reader'],
    'db_owner with a denial' => ['alter role db_owner add member reader
        if cast(serverproperty(\'ProductMajorVersion\') as int) >= 15 exec(\'deny view any sensitivity classification to reader\')'],
]);

it('reads the default schema of the user, whatever it is called', function () {
    asReader('create schema db_app
        GO
        alter role db_owner add member reader
        alter user reader with default_schema = db_app
        GO
        create table db_app.own (id int primary key)', function (Connection $connection): void {
        $database = (new SchemaReader)->read($connection, new SqlServerInspector, 'dbo.migrations');

        expect(array_column($database->tables, 'name'))->toBe(['own'])
            ->and(array_map(fn (Problem $problem): string => $problem->key(), $database->problems))
            ->toContain('table:dbo.plain', 'table:dbo.hidden');
    });
});

// SQL Server looks for an unqualified name in "dbo" after the user's own schema.
it('reads the migrations where Laravel finds them from a default schema db_app', function (string $ownTable, array $recorded, array $others) {
    asReader("create schema db_app
        GO
        alter role db_owner add member reader
        alter user reader with default_schema = db_app
        GO
        insert into dbo.migrations (migration, batch) values (N'in_dbo', 1)
        {$ownTable}", function (Connection $connection) use ($recorded, $others): void {
        $database = (new SchemaReader)->read($connection, new SqlServerInspector, 'migrations');

        expect($database->migrations)->toBe($recorded)
            ->and($database->tables)->toBe([])
            ->and(array_values(array_filter(
                array_map(fn (Problem $problem): string => $problem->key(), $database->problems),
                fn (string $key): bool => str_ends_with($key, '.migrations'),
            )))->toBe($others);
    });
})->with([
    'only dbo has one' => ['', ['in_dbo'], []],
    'both have one' => ["create table db_app.migrations (id int identity primary key, migration nvarchar(255) not null, batch int not null)
        GO
        insert into db_app.migrations (migration, batch) values (N'own', 1)", ['own'], ['table:dbo.migrations']],
]);

it('stops where the default schema of the user does not exist', function () {
    asReader('alter role db_owner add member reader
        alter user reader with default_schema = nowhere', function (Connection $connection): void {
        expect(fn () => (new SchemaReader)->read($connection, new SqlServerInspector, 'migrations'))
            ->toThrow(RuntimeException::class, 'no current schema');
    });
});

// The second net, for a hiding that the check does not know of. Each table has one kind of definition.
it('stops at a definition that reads as NULL', function (string $table) {
    asReader("create table {$table}\nGO\ngrant select on t to reader", function (Connection $connection): void {
        $check = new ReflectionMethod(SqlServerInspector::class, 'assertAllIsVisible');
        $read = new ReflectionMethod(SqlServerInspector::class, 'readColumns');
        $problems = [];
        $inspector = new SqlServerInspector;

        expect(fn () => $check->invoke($inspector, $connection))->toThrow(RuntimeException::class)
            ->and(fn () => $read->invokeArgs($inspector, [$connection, &$problems]))
            ->toThrow(RuntimeException::class, 'may not see the whole database');
    });
})->with([
    'of a default' => ['t (a int default 5)'],
    'of a computed column' => ['t (a int, b as (a + 1))'],
    'of a check' => ["t (a nvarchar(255) check (a in (N'x')))"],
]);
