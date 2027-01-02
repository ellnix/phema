# Phema

Phema writes the structure of your database into one PHP file, `database/schema.php`, using Laravel's schema builder. It can load that file into an empty database.

A new developer, a test server or a CI job then gets the current tables in one step, without running every migration. Unlike a SQL dump, the file is ordinary Laravel code: you can read it, review its changes in a pull request, and, for common column types, load it on another database engine than the one it came from. Your migrations stay where they are.

It holds structure only, not rows. A migration that inserts rows counts as run after a load, so those rows are missing: put such data in a seeder.

Phema is inspired by the `schema.rb` of Ruby on Rails.

## An example

```php
<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Phema\PhemaSchema;

return new class extends PhemaSchema
{
    public function definition(): void
    {
        Schema::create('posts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id');
            $table->string('title', 255);
            $table->text('body')->nullable();
            $table->dateTime('published_at', 0)->nullable();
            $table->index(['published_at'], 'posts_published_at_index');
            $table->foreign(['user_id'])->references(['id'])->on('users')->onDelete('cascade');
        });

        // ... one Schema::create() for each other table
    }

    public function migrations(): array
    {
        return [
            '0001_01_01_000000_create_users_table',
            '2026_01_01_000000_create_posts_table',
        ];
    }
};
```

This one comes from SQLite. The same migrations on another engine give a file that differs in details, such as integer types and the names of foreign keys.

The file is deterministic: the same structure, migrations and settings give the same bytes, so it only changes in git when your database does.

> [!WARNING]
> `schema.php` is PHP that runs when you load it. Trust it, and review it, like a migration.
> A load [checks the SQL expressions](#a-load-refuses-an-expression) that a dump copies from a database. That does not make a file from an untrusted source safe: it can run any PHP.
>
> Column defaults and table and column comments are copied as they are, including any secrets in them.

## Requirements

- PHP 8.3 or newer
- Laravel 12.20 or newer, or Laravel 13. Laravel 12.20 is the declared minimum; the oldest version the tests run on is 12.77.
- MySQL 8.0, MariaDB 10.6, PostgreSQL 14, SQLite 3.37 or SQL Server 2017, or newer

SQL Server needs the `pdo_sqlsrv` extension and Microsoft's ODBC driver. Azure SQL is not tested.

## Installation

```bash
composer require ellnix/phema
```

Laravel discovers the package by itself. To change the settings, publish the config file to `config/phema.php`:

```bash
php artisan vendor:publish --tag=phema-config
```

## Everyday use

In your local environment you usually have nothing to do. When you run a migration command, Phema updates `database/schema.php`:

```bash
php artisan migrate
```

```
Schema dumped to [database/schema.php].
```

Commit the file together with your migrations.

If the database holds something that cannot be dumped, such as a view, `migrate` still succeeds, the old file stays and the list of problems is printed. See [What cannot be dumped](#what-cannot-be-dumped).

To write it for the first time, or after a change made without migrations:

```bash
php artisan phema:dump
```

To set up a new database from it:

```bash
php artisan phema:setup
```

This loads the file and then runs `migrate`, so migrations that the file does not list run as usual.

To drop everything and start again:

```bash
php artisan phema:setup:fresh
```

Tests that use `RefreshDatabase` do not load this file: they run `migrate:fresh`.

## Commands

Every command takes `--database=` to choose a connection. There is one schema file, so `phema:dump --database=other` overwrites it with the structure of `other`.

### `phema:dump`

Writes the structure of the database, and the names of the migrations that have run, to the schema file. With read and write servers, it reads from the write server. It says whether the file changed, what the `ignore` setting left out, and how many tables it skipped for lacking the connection's prefix.

If anything cannot be written into the file, it lists all of it, leaves the old file alone and exits with status 1. See [What cannot be dumped](#what-cannot-be-dumped).

### `phema:load`

Loads the schema file and records its migrations, without running any migration.

It refuses a database that already has tables; `--force` loads anyway, as `--ignore-existing-tables` does for `phema:setup`. It never drops or changes an existing table, so loading over a table of the same name fails. Unlike `phema:setup`, it does not ask in production and does not offer to create a missing database.

It loads structure, not rows: a migration that also inserted rows is recorded as run, so its table stays empty.

Each migration is recorded as a batch of its own, so `migrate:rollback` afterwards rolls back one migration at a time.

On PostgreSQL, SQLite and SQL Server a failed load leaves nothing behind. MySQL and MariaDB cannot roll back a `CREATE TABLE`, so the tables created before the failure stay, and no migration is recorded.

On MariaDB, if a table in another database already has a foreign key to a table that the load creates, and the database user has no rights on that other database, Phema cannot see that key, so a load can succeed although the key does not fit the new table.

### `phema:setup`

Loads the schema file and then runs `migrate`.

- It never drops anything, and stops if the database already has tables. `--ignore-existing-tables` loads anyway, as `--force` does for `phema:load`.
- Like `migrate`, it offers to create a missing database, except on SQL Server, where you create it first.
- It refuses a connection that can reach more than one server, see [When a setup is refused](#when-a-setup-is-refused).
- It asks for confirmation in production, that is when `APP_ENV` is exactly `production`. `--force` skips that question, and also creates a missing database without asking. `--force` never skips the check for existing tables.

### `phema:setup:fresh`

Drops all tables, as `migrate:fresh` does, then loads the schema file and runs `migrate`. `--drop-views` drops views too, and `--drop-types` drops types (PostgreSQL only). It asks for confirmation only in production; everywhere else, staging included, it drops without asking. `--force` skips the question and creates a missing database without asking, as for `phema:setup`.

**What it drops** is more than the tables Phema knows:

- every table of the connection, including those without its prefix
- on PostgreSQL, the tables of every schema in the `search_path`, together with whatever depends on them
- on SQL Server, the tables of every schema of the database
- on SQLite, everything in the database file, including views and triggers

**What stays**, except in a SQLite file: views without `--drop-views`, functions, procedures and events (on SQL Server also sequences and types). On PostgreSQL also types without `--drop-types`, sequences of their own, materialized views even with `--drop-views`, and the tables under `dont_drop` in the connection, by default `spatial_ref_sys`. Views that depend on a dropped PostgreSQL table, materialized ones included, go with it.

**Before it drops anything** it prints the connection, the database and the kinds of objects it will drop, also with `--quiet`. With `--silent` it shows nothing at all. It drops nothing when one of its checks fails, see [When a setup is refused](#when-a-setup-is-refused). A file as `phema:dump` writes it is first run in a dry run, so that what Phema itself would refuse is found before the wipe. If the load fails after the wipe, on something only the database server can tell, the old tables are gone, except on SQL Server.

**On SQL Server** the wipe and the load run in one transaction. If the load fails, the old tables, their rows and keys are still there. Pending migrations run after it, so a failed migration does not bring the old tables back. Keep in mind:

- Until the load is done, other sessions wait for the tables, and also when they only list tables. The wipe waits for sessions that hold locks on them, for example a transaction that wrote to one. By default neither wait has a time limit, so stop the application first.
- A view or function that is bound to a table's schema (`SCHEMABINDING`) stops the wipe, and nothing is dropped. `--drop-views` takes care of the views.
- Dropped ledger tables stay in the database under another name. The command names them before it asks or drops.

`phema:setup` and `phema:setup:fresh` never load Laravel's own `database/schema/*.sql` dumps.

## Preparing the test database

`Phema\Testing\RefreshDatabaseFromSchema` takes the place of Laravel's `RefreshDatabase`. It prepares the test database from the schema file and the migrations that are not in it yet, instead of running every migration. Everything else is `RefreshDatabase`: the database is prepared once per test run, or once per process with parallel testing, and each test runs in a transaction.

With Pest, in `tests/Pest.php`:

```php
use Phema\Testing\RefreshDatabaseFromSchema;

pest()->extend(Tests\TestCase::class)
    ->use(RefreshDatabaseFromSchema::class)
    ->in('Feature');
```

With PHPUnit:

```php
use Phema\Testing\RefreshDatabaseFromSchema;
use Tests\TestCase;

class OrderTest extends TestCase
{
    use RefreshDatabaseFromSchema;
}
```

**The database is not the same as after `migrate:fresh` in two ways.** Check both before you switch:

- **Rows that migrations inserted are missing.** The schema file holds no data, and the migrations recorded in it do not run. Tests that rely on such rows need a seeder, for example through `protected $seed = true;`.
- **Tables that recorded migrations made on another connection are missing.** The file describes one database. A test suite that needs them should stay on `RefreshDatabase`.

The preparation is `phema:setup:fresh`, so **it drops every table** of the test database, and refuses as that command does: in production, with destructive commands prohibited, or when a [check fails](#when-a-setup-is-refused).

The trait also refuses a database that has no migrations table and yet holds something the preparation would drop, where `migrate:fresh` would keep it: it may not be a test database, for instance when a cached configuration ignores the settings in `phpunit.xml`. That is tables, views with `$dropViews` (and always on SQLite, where the wipe takes them anyway), and on PostgreSQL types with `$dropTypes`. The migrations table is the configured one, with the connection's prefix. What `db:wipe` keeps does not count, nor does what an extension owns.

On MySQL and MariaDB a preparation that failed half way can leave such a database; `phema:setup:fresh`, run by hand against it, clears it. Such a command does not read `phpunit.xml`, so give it the test settings, for example with `--env=testing` and a `.env.testing`, and check the database it names: outside production it does not ask. With parallel testing, `--recreate-databases` clears it instead.

The preparation never asks and never forces, so unlike `migrate:fresh` in a test run it does not create a missing database. It fails when there is no schema file, and it never writes one. If the schema file was edited beyond what Phema can check, `phema:setup:fresh` warns, but the trait does not show that warning when the preparation succeeds.

`$seed`, `$seeder`, `$dropViews` and `$dropTypes` work as with `RefreshDatabase`. `$dropTypes` is for PostgreSQL only: elsewhere the preparation fails before it drops anything. Another option added in `migrateFreshUsing()` fails it too.

Replace `RefreshDatabase` wherever it is used: a test class that uses it again, under a parent with this trait, goes back to `migrate:fresh`. A class with its own `migrateDatabases()` replaces the preparation too; the `beforeRefreshingDatabase()` and `afterRefreshingDatabase()` hooks work as before. To keep `LazilyRefreshDatabase`, use both in one class:

```php
use LazilyRefreshDatabase, RefreshDatabaseFromSchema {
    LazilyRefreshDatabase::refreshDatabase insteadof RefreshDatabaseFromSchema;
    RefreshDatabaseFromSchema::migrateDatabases insteadof LazilyRefreshDatabase;
}
```

## Configuration

`config/phema.php` has four settings:

| Setting | Default | Environment variable |
|---|---|---|
| `dumps_enabled` | `true`. When off, nothing writes the file, neither `phema:dump` nor the automatic update. | `PHEMA_DUMPS_ENABLED` |
| `auto_dump_on_migration` | On only when `APP_ENV` is `local`. | `PHEMA_AUTO_DUMP_ON_MIGRATION` |
| `schema_file` | `database/schema.php`. A relative path starts at the application's directory. | `PHEMA_SCHEMA_FILE` |
| `ignore` | `[]`, see below. | none |

The two switches take `true`, `false`, `on`, `off`, `yes`, `no`, `1` or `0`; an empty value counts as off. Anything else is reported as an error.

For example, to stop the automatic update on one machine, add this to its `.env`:

```
PHEMA_AUTO_DUMP_ON_MIGRATION=false
```

## Limits of the automatic update

The file is updated when a migration command ends. Only the default connection counts.

If a migration, or the command that ran it, fails after a migration has begun, the old file stays and a warning says so. When no migration had finished, the warning says the file "may be out of date": a failed migration can leave changes behind, unless the database rolled it back.

Do not commit a file dumped while a migration is half applied: it holds the table but not the migration, so `phema:setup` fails on it. Fix the migration and run it first; the file is then updated.

After `migrate:reset` the file describes an empty database, because the database is empty.

In these cases the file is left as it was **without a word**. Run `php artisan phema:dump` after them:

- the process was killed, or something in it called `exit()`, before the command ended
- the migrations were started from a web request, not from the console
- the migrations ran inside a command that keeps running, such as `queue:work` or `schedule:work`: the file is updated only if that command ends normally, not if it is killed. An interactive `tinker` session never updates it
- a `CommandFinished` listener of your application threw or returned `false`, which keeps the end of the command from Phema
- `migrate:fresh` emptied the database and then failed before any migration ran, for example on a `database/schema/*.sql` file that does not load

One case does the opposite and writes the file. If a command of your own runs `migrate:refresh` with `$this->call()`, catches a failure between the rollback and the new migration run, and still succeeds, the emptied database is dumped: the file then describes an empty database. Fix the migration and migrate again, or restore the file from git.

## What cannot be dumped

Phema writes only what the schema builder can create again exactly, apart from the [differences below](#differences-after-a-load). The only raw SQL in the file is a database expression: inside `DB::raw()` for a default, and as the argument of `storedAs()`, `virtualAs()` or, on SQL Server, `computed()` for a generated column. Anything else stops the dump with a list:

```
Phema cannot describe 2 parts of this database. database/schema.php was not changed.

  index:posts.posts_title_recent   has a WHERE clause
  view:monthly_report              views are not supported

To leave them out, add these keys to "ignore" in config/phema.php.
If your application depends on them, use Laravel's schema:dump instead.
```

On SQL Server the last line is left out.

The main cases:

- views, triggers, functions, procedures and events
- check constraints, other than the ones `enum()` creates
- enum types, domains, sequences of their own, exclusion constraints, row-level security and table inheritance
- on SQL Server, `varchar` and `char` columns (Laravel creates only `nvarchar` and `nchar`), `money`, `xml` and your own types, comments, enum columns with a collation of their own, and columns whose default or computed value uses a function of your own or a sequence
- on SQL Server, indexes with `INCLUDE` columns, columnstore indexes, temporal, memory-optimised and ledger tables, statistics made by hand, synonyms, security policies, and extended properties on tables, their columns and their constraints
- partitions and virtual tables
- indexes on an expression, on part of a column, with a condition or in descending order
- column types without an exact builder method, such as `longblob`, `bit`, `money`, arrays, `numeric` without a precision, or `varchar(100)` on SQLite
- foreign keys into another schema or to a table outside the prefix, tables in other schemas of a PostgreSQL `search_path`, and on SQL Server tables in any schema but the user's default one
- names that contain a dot or ` as `, which Laravel would read as two names
- on PostgreSQL, a generated column that computes from a `varchar` without a length
- on PostgreSQL, an expression with a `?` operator, which PDO takes for a parameter
- on PostgreSQL, a default or generated column that uses a function of your own or of an extension, such as `uuid_generate_v4()` (the built-in `gen_random_uuid()` is fine). Functions of `postgis` and `vector` are fine in a column that has a type of that extension

Phema reads only the connection's current database or schema and, with a table prefix, only the tables that carry it.

**Use Laravel's [`schema:dump`](https://laravel.com/docs/migrations#squashing-migrations) instead** if your application depends on any of these, except on SQL Server, where Laravel has none. It uses the database's own dump tool and keeps far more, such as views, triggers and functions, in the SQL of that one engine. Scheduled events of MySQL and MariaDB are not included.

SQL Server can hold comments, but Laravel's `comment()` writes none there, so a comment added in another way cannot be written into the file. To leave the comments of all tables and columns out, add `option:*.comment` to `ignore`. A comment on a constraint is reported as an extended property, such as `option:posts.posts_price_default.property.MS_Description`.

## Ignoring objects

To leave something out of the file, add its key to `ignore`:

```php
'ignore' => [
    'table:pulse_*',
    'view:monthly_report',
    'index:posts.posts_title_recent',
],
```

A `*` matches any text. You rarely have to work a key out: when a dump fails, it prints the key of each problem.

| Key | Leaves out |
|---|---|
| `table:events` | a table with all its parts |
| `column:posts.title` | one column |
| `primary:posts` | the primary key of a table |
| `index:posts.posts_title_index` | one index |
| `foreign:posts.posts_user_id_foreign` | one foreign key |
| `foreign:posts.user_id>users.id` | a foreign key without a name, as on SQLite |
| `view:monthly_report` | a view |
| `trigger:posts.touch` | a trigger |

Other kinds follow the same pattern, such as `check`, `option`, `partition`, `function`, `procedure`, `sequence`, `type` and `event`.

- A SQL Server view of another schema is named as `view:schema.name`, so a view with a dot in its own name can share a key with one.
- Names match with their case. Where the server ignores case in table names, as MySQL and MariaDB can (`lower_case_table_names`) and SQL Server does with most collations, case makes no difference.
- Only the named part is left out. Ignoring `partition:events` keeps `events` as an ordinary table. A partitioned table on PostgreSQL has one table for each partition, so to leave all of it out use `table:events*`. That also matches a table such as `events_archive`. On PostgreSQL each partition needs its own key too, such as `partition:events_2024`, and becomes an ordinary table.
- After a load, whatever was left out does not exist, and the migration that created it counts as run. You have to create it yourself. The same goes for tables a migration creates on another connection.
- A primary key is named by its table alone, and `index:` patterns never match it.
- What depends on an ignored part is reported as a problem of its own: an index or foreign key that uses an ignored column, a foreign key to an ignored table, an expression that mentions an ignored column, and so on. Ignore those too, or keep the part.
- Each dump lists what was left out. The file itself holds no trace of it.

## Loading on another engine

A file from one engine loads on the others if it uses only what they all accept: the common column types, literal defaults, enums, primary, unique and plain indexes and foreign keys. In addition:

- index names are unique in the whole schema, not only in their table
- names are at most 63 bytes long and do not differ only in case
- indexed columns have a bounded length, and an index is at most 3,072 bytes on MySQL and MariaDB

Outside that, loading fails with an error, or Laravel ignores the feature, as it does with `unsigned` and comments on SQLite. Some ignored features change behaviour: PostgreSQL and SQLite drop `ON UPDATE CURRENT_TIMESTAMP` and make invisible columns visible; MySQL, MariaDB and SQLite drop identity on a column outside the primary key, `nulls not distinct` and deferrable keys. Full-text and spatial indexes do not load on SQLite, and a collation such as `utf8mb4_bin` only exists on MySQL and MariaDB.

When a table uses `geometry`, `geography` or `vector`, loading on PostgreSQL creates the `postgis` or `vector` extension first.

A team should dump from one engine. MySQL and MariaDB developers who run the same migrations, with `collation` set in the connection, get the same file, unless a migration uses raw expressions or declares `char(36)` itself. SQLite in particular does not keep string lengths, integer sizes or comments, so a file dumped there differs from one dumped on a server. Developers who run SQLite beside a team on another engine should [turn the automatic update off](#configuration).

A file dumped on SQL Server needs care elsewhere:

- `geography` columns become `geometry` on MySQL, MariaDB and SQLite. MySQL gives them SRID 4326.
- `computed()` columns, and collations of SQL Server, load on SQL Server only.
- A precision of 7, as in `dateTime('seen_at', 7)`, fails to load on MySQL and MariaDB.

### Loading into SQL Server

A file from another engine may need changes by hand:

- SQL Server allows no foreign key that closes a cycle, or a second path, of cascading actions. A `parent_id` that points to its own table with `cascadeOnDelete()` or `nullOnDelete()` is the usual case. The error names the key: remove its `onDelete()` or `onUpdate()` action, and do that work in the application. Phema never changes an action itself, except `restrict`, which it writes as `no action`: for rows they act the same.
- `storedAs()` and `virtualAs()` are refused, as Laravel would create ordinary columns. Write them as `$table->computed('name', '...')`, with `->persisted()` for a stored one and the expression in SQL Server's own SQL. Such a file loads on SQL Server only.
- A unique index allows only one row with `NULL`, where the other engines allow many.
- `json()` and `jsonb()` columns become `nvarchar(max)`. A later dump writes `longText`, which is `text` on PostgreSQL.
- `set()`, `vector()`, `fullText()`, an index on `text()` or `longText()`, and a spatial index on `geometry` fail to load.
- Laravel ignores comments, `invisible()`, `useCurrentOnUpdate()`, `deferrable()`, `nullsNotDistinct()` and `generatedAs()`.
- `tinyInteger()` holds 0 to 255, so negative values do not fit.
- A primary key holds values of at most 900 bytes, another index at most 1,700, and a character of a `string()` takes two. A longer key is created, and an insert of a long value then fails.

## Differences after a load

Dumped and loaded on the same engine, the structure is the same, except for this:

| Engine | In the dumped database | After loading |
|---|---|---|
| PostgreSQL | `timestamp` and `time` without a precision | precision 6, which is what they had |
| PostgreSQL | `varchar` without a length | `text`, with the same limits |
| PostgreSQL | a plain unique index | a unique constraint: drop it with `dropUnique`, not `dropIndex` |
| MySQL, MariaDB | integer display widths, except `tinyint(1)` | no width |
| MySQL, MariaDB | no row format, while the connection's `engine` setting names one | that row format |
| MySQL, MariaDB | a foreign key with `RESTRICT` or `NO ACTION` | no action written: they act the same on rows, so the file does not carry `restrict` to PostgreSQL or SQLite; `on delete no action` is written where MariaDB cannot make the key without it. On MariaDB one later change differs: with `on update cascade` and both columns nullable, making the child column `not null` is allowed with `NO ACTION` and refused with `RESTRICT` or no clause |
| SQLite | an inline `UNIQUE` | a unique index with Laravel's usual name |
| SQLite | `int`, `tinyint`, `smallint`, `mediumint` or `bigint` outside the primary key; inside it they cannot be dumped | `integer`, which stores the same values |
| SQLite | `INTEGER PRIMARY KEY` without `AUTOINCREMENT` | with it: the highest deleted id is not used again |
| SQLite | type names in capitals | lower case |
| SQLite | a foreign key with a name | the same key without it |
| SQL Server | a unique constraint | a unique index |
| SQL Server | `numeric` | `decimal`, which is the same |
| SQL Server | a literal default such as `((5))` | written as Laravel writes it, `('5')`, with the same value |
| SQL Server | a foreign key or enum check added `WITH NOCHECK` | checked; new rows are treated the same |
| SQL Server | a default of `NULL` | no default |

On another engine, `char(36)` from MySQL or older MariaDB becomes a native UUID column where there is one, which rejects other text, and `numeric` from SQLite becomes `decimal` with precision 38 and scale 10.

Never preserved: auto-increment counters, the names of primary key, check, default and `NOT NULL` constraints, the order of indexes, grants and owners, tablespaces, comments on indexes and constraints (on SQL Server a comment on a constraint stops the dump instead), and the list of installed PostgreSQL extensions. On MySQL and MariaDB also not: index and column options that InnoDB accepts and ignores (`USING HASH`, `KEY_BLOCK_SIZE` on an index, `COLUMN_FORMAT`, `STORAGE`), `AUTOEXTEND_SIZE`, and an explicit `TRANSACTIONAL=1` on an Aria table. On SQL Server also not: filegroups, the `vardecimal` storage format, and extended properties on the database, on schemas, on indexes and on other things than tables, columns and constraints.

## Database privileges

MySQL and MariaDB show a user only what the user has privileges on, and Phema cannot report what it cannot see. Dump with a user that has these privileges on the database:

```sql
GRANT SELECT, SHOW VIEW, TRIGGER, EVENT, EXECUTE ON your_database.* TO 'your_user'@'%';
```

A user without `TRIGGER`, `EVENT` or `EXECUTE` does not see triggers, events or routines, and the dump leaves them out **without saying so**.

A user with privileges on single tables gets a file with only those tables, also without a word.

MariaDB also hides foreign keys from a user with neither `REFERENCES` nor `SHOW VIEW`. The dump then stops and says so.

PostgreSQL shows the whole structure to every role, so a dump needs no privileges on your tables, only `USAGE` on the schema and `SELECT` on the `migrations` table.

SQL Server also hides things without an error, so Phema dumps only for a member of `db_owner`, or for a user with these permissions and no `DENY` of them or of `CONTROL`:

```sql
GRANT VIEW DEFINITION TO your_user;
GRANT VIEW ANY SENSITIVITY CLASSIFICATION TO your_user; -- SQL Server 2019 and newer
GRANT SELECT ON migrations TO your_user;
```

Otherwise the dump stops and says which to grant. A persisted computed column that is `NOT NULL` also needs `SELECT` on its table.

Loading needs the privileges your migrations need.

## Server settings

- MySQL: with `sql_generate_invisible_primary_key` on, the server adds a key to each loaded table that has none.
- PostgreSQL: a load runs in one transaction and locks every table it creates. With default settings, a schema of well over a thousand tables needs a higher `max_locks_per_transaction`.
- SQL Server: where the user's default schema is not `dbo` and there is a `dbo.migrations` table, a load records the migrations there, as `migrate` does, even if that table belongs to another application.
- SQL Server: a table prefix that holds `?` or `:` can make Laravel's own queries fail, for example `p?:x_`. The load then fails, and `phema:setup:fresh` drops nothing.
- PostGIS on Laravel 12: `phema:setup:fresh --drop-views` fails on the views of the extension, and nothing is dropped. Leave out `--drop-views`.

### A load refuses an expression

The defaults and generated columns in the file hold SQL that was copied from a database. If that database belongs to someone who can write anything into it, the SQL must not do more than its place allows. So a load refuses a table, before creating anything of it, when an expression in it (a default, `storedAs()`, `virtualAs()` or `computed()`) could be read differently by the target database and reach beyond its place. The message names the table and the column. Ordinary expressions are not affected, and `phema:dump` already reports an expression that its own database would refuse.

This check runs while the tables are being created, and on MySQL and MariaDB the tables created before the refused one stay. `phema:setup:fresh` also makes it before it drops anything.

Also refused:

- with `PDO::ATTR_EMULATE_PREPARES` on, an expression that contains `;`, even inside a string (MySQL, MariaDB, PostgreSQL)
- before PHP 8.4, also without it, an expression that contains `;` in a table whose SQL contains `?` or `:` (MySQL, MariaDB, PostgreSQL)
- an enum column whose name has a double quote, on PostgreSQL, SQLite and SQL Server
- on SQL Server, a non-ASCII character in a string written without `N` in an expression, as in `DB::raw("'é'")`: write `N'é'`. Plain defaults need nothing
- on SQL Server, a backslash right before a line break in a default, another expression or an enum value, where both would be lost
- on MySQL and MariaDB, an `enum()` or `set()` value in which only a backslash escapes a quote, as in `a\'b` (write `a''b`), and a backslash in the JSON path of `storedAsJson()` or `virtualAsJson()`
- before PHP 8.4, a table prefix with `?` or `:`, on MySQL and MariaDB. `phema:dump` refuses it too

`phema:dump` does not report the two `;` cases, because they depend on the PHP version and the connection that load the file.

PostgreSQL writes casts with `::`, so on PHP 8.3 the rule about `?` or `:` hits nearly every expression there with a `;`, such as a generated column that joins text with `'; '`, although `phema:dump` succeeded. Plain text defaults are not affected. Load with PHP 8.4 or later and without emulated prepares.

## When a setup is refused

`phema:setup:fresh` checks what it can first, and drops nothing if a check fails. These checks do not catch every way a load can fail. It refuses when:

- the schema file is missing, is not valid PHP, does not return a Phema schema, or lists something else than migration names. For a file as `phema:dump` writes it, also with tables, columns or indexes added or removed by hand in that same form and with the methods a dump uses, it first runs `definition()` without sending anything, which finds errors such as a [refused expression](#a-load-refuses-an-expression) or enum column. Any other file is not run before the wipe, because running it twice could load something else: you get a warning, and its errors show during the load. What only the database server can tell, such as a type it does not have or a foreign key it rejects, always shows during the load, after the wipe. On SQL Server a failed load undoes the wipe, so there no warning is needed
- the connection can reach more than one server: a list under `write`, or several hosts
- a `::read` connection is configured differently from the write server
- the load would go to another database or schema than the one that is wiped
- a relative SQLite path is used and the command runs outside the application's directory. Configure an absolute path, or run the command from there
- the SQLite path is a `file:` URI
- the SQLite database is in use by an open transaction, or by anyone while it is in WAL mode. It may wait a minute before it says so, so stop other processes that use the file first. A database in WAL mode is put back into WAL mode afterwards
- `--drop-types` is given for another engine than PostgreSQL
- `DB::prohibitDestructiveCommands()` is on
- on SQL Server, the connection names no database or a system database such as `master`, has no current schema, has `PDO::ATTR_CASE` set to `CASE_UPPER` or an open transaction, or the database holds memory-optimised tables, which you have to drop first
- the connection would make every load fail: under the `NO_BACKSLASH_ESCAPES` SQL mode of MySQL and MariaDB, where defaults and comments would be damaged, on PostgreSQL without a current schema, or with a [refused table prefix](#a-load-refuses-an-expression)

`phema:setup` shares the rules about reaching one server: it refuses a list under `write`, several hosts, and a `::read` connection that is configured differently from the write server. Several `read` servers beside one `write` server are fine. On Laravel 12, `phema:setup` then needs the database to exist on the read server too. Where it does not yet, create it on the write server and run `phema:setup --database=name::write`.

`phema:load` and `phema:setup` also refuse a SQL Server connection that names no database or a system database, or has no current schema, the `NO_BACKSLASH_ESCAPES` SQL mode, PostgreSQL without a current schema, and a [refused table prefix](#a-load-refuses-an-expression).

## Acknowledgements

- Ruby on Rails for their `schema.rb` file
- [`kitloong/laravel-migrations-generator`](https://github.com/kitloong/laravel-migrations-generator) for solving the problem of turning a database into a giant Laravel migration

## License

[MIT](LICENSE)
