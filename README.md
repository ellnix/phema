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
- a command that keeps running (`queue:work`, `schedule:work`, `tinker`) migrated: the update waits until it ends
- a command of your own ran `migrate:refresh` with `$this->call()`, caught its failure and still succeeded

## Configuration

Run `php artisan vendor:publish PROVIDER_NOT_YET_DETERMINED` to publish the default phema configuration file in `config/phema`.

## Acknowledgements

- Ruby on Rails for their `schema.rb` file
- [`kitloong/laravel-migrations-generator`](https://github.com/kitloong/laravel-migrations-generator) for solving the problem of turning a database into a giant laravel migration

