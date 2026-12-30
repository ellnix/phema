# Phema: an Eloquent PHP database schema

Phema allows you to generate a php schema based on the final version of your database after all migrations run. Get a database up-and-running without running thousands of migrations, in a portable way.

Inspired by ruby on rails' schema.rb and grateful to [kitloong/laravel-migrations-generator](https://github.com/kitloong/laravel-migrations-generator) for the database structure dumping work.

## Is this library for you?

- Would you like to avoid keeping SQL dumps that are not portable between databases?
- Would you like to keep your migration history in your project?
- Would you like to have a quick(er) way to bring up a fresh new database for testing or experimenting?

Then `phema` is for you!

## How it works

Phema provides a `phema:dump` command that will generate a `database/schema.php` file for you based on your current database structure, including your migrations state.

This schema file can then be used to quickly bootstrap a new database using the `phema:setup` command.

Phema by default updates the `database/schema.php` file automatically when you run migrations or roll them back. To disable this behavior temporarily or permanently, see the configuration section.

The update happens when a migration command ends, so in these cases the file is left as it was, without a word. Run `phema:dump` after them:

- the process was killed, or something in it called `exit()`, before the command ended
- the migrations were started from a web request, not from the console
- the migrations ran inside a command that keeps running, such as `queue:work` or `schedule:work`: the file is updated only if that command ends normally, not if it is killed. An interactive `tinker` session never updates it
- a `CommandFinished` listener of your application threw or returned `false`, which keeps the end of the command from Phema
- `migrate:fresh` emptied the database and then failed before any migration ran, for example on a `database/schema/*.sql` file that does not load

One case does the opposite and writes the file. If a command of your own runs `migrate:refresh` with `$this->call()`, catches a failure between the rollback and the new migration run, and still succeeds, the emptied database is dumped: the file then describes an empty database. Fix the migration and migrate again, or restore the file from git.

## Setting up a database

`phema:setup` loads the schema file and then runs `migrate`. It never drops anything, and stops if the database already has tables; `--ignore-existing-tables` loads anyway. Like `migrate`, it offers to create a missing database.

`phema:setup:fresh` drops all tables first, as `migrate:fresh` does, with `--drop-views` and `--drop-types` (PostgreSQL only). It drops every table of the connection, including those without its prefix, on PostgreSQL in every schema of the `search_path` together with whatever depends on them, and on SQLite everything in the database file.

Before it drops anything it prints the server's answer about what will be dropped, also with `--quiet` (`--silent` shows nothing at all). It refuses, without dropping, when it cannot be sure: the schema file is unusable, the connection can reach more than one server (a list under `write`, or several hosts), a `::read` connection is configured differently from the write server, the load would go to another database or schema than the wipe, a relative SQLite path is run from outside the application, a SQLite database is in use by another writer, or by anyone in WAL mode, or `DB::prohibitDestructiveCommands()` is on. If the load fails after the wipe, the old tables are gone.

Both take `--database`, ask for confirmation in production (only when `APP_ENV` is exactly `production`) and take `--force` to skip the question, which also creates a missing database without asking. `--force` never skips the check for existing tables.

`phema:setup` refuses a connection that can reach more than one server, or such a `::read` connection, too. Several `read` servers beside one `write` server are fine, but on Laravel 12 the database must also exist on the read server; where it does not yet, create it on the write server and use `--database=name::write`.

Neither loads Laravel's own `database/schema/*.sql` dump.

## Configuration

Run `php artisan vendor:publish PROVIDER_NOT_YET_DETERMINED` to publish the default phema configuration file in `config/phema`.

## Acknowledgements

- Ruby on Rails for their `schema.rb` file
- [`kitloong/laravel-migrations-generator`](https://github.com/kitloong/laravel-migrations-generator) for solving the problem of turning a database into a giant laravel migration

