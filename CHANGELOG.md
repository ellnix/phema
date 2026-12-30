# Changelog

All notable changes to `ellnix/phema` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Load a PHP schema into an empty database with `phema:load`.
- `phema:setup` loads the schema into a new database, creating it if you agree, and runs the pending migrations. It refuses a database that has tables unless given `--ignore-existing-tables`.
- `phema:setup:fresh` drops all tables and sets the database up again.
- `phema:setup` and `phema:setup:fresh` refuse a connection that can reach more than one server.
- Record loaded migrations so later migration runs continue from the correct batch.
- `phema:dump` writes the database structure to a PHP schema file (SQLite, PostgreSQL).
- The schema file is updated after migrations, by default in the local environment.
- MySQL and MariaDB support for `phema:dump` (#7).

### Fixed

- On PHP 8.3, `?` or `:name` in a default, comment or name could be rewritten while loading, or while reading MySQL and MariaDB.
- Loading into PostgreSQL with `standard_conforming_strings` off no longer changes backslashes.
- Loading on PHP 8.3 refuses an expression with ";" in a table whose statement has to be sent unprepared, and every version refuses it with emulated prepares, since it could run as a statement of its own.
- A schema file is refused if an expression in it would not stay in its place on the database that loads it, which may end a string elsewhere than the dumped one did. Such a load could leave out columns and report success. A dump names such an expression as a problem, and a default is loaded in parentheses.
