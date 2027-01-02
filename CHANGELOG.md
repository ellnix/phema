# Changelog

All notable changes to `ellnix/phema` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.4.0] - 2027-01-02

### Added

- SQL Server 2017 and newer is supported: `phema:dump`, the automatic update, `phema:load`, `phema:setup`, `phema:setup:fresh` and the test trait. There `phema:setup:fresh` wipes and loads in one transaction, so a schema file that fails to load leaves the old tables in place. See the README for what cannot be dumped and what a file from another engine may need.

### Fixed

- On MySQL and MariaDB a load no longer changes `enum()` and `set()` values that contain a backslash: the server took it for an escape, so that `a\b` became `a` and a backspace. `phema:dump` wrote no such value for these or any other engine, so only a file edited by hand was affected. If such a file doubles the backslashes to make up for it, halve them again, or both are stored. A value in which only a backslash escaped a quote, such as `a\'b`, is now refused; write the quote twice, as in `a''b`. On these servers a load also refuses a backslash in the JSON path of `storedAsJson()` or `virtualAsJson()`, with which the column read another key.
- `phema:load`, `phema:setup` and `phema:setup:fresh` now check and write the columns that a hand-edited schema file changes with `->change()`, and values it gives as objects such as `str()`, like those of new columns. Before, a raw default or generated expression in a changed column could do more to the table than its place allows, and a default or comment could be stored as other text than the file's. `phema:dump` writes neither.

## [0.3.0] - 2027-01-01

### Added

- A `Phema\Testing\RefreshDatabaseFromSchema` test trait, used like Laravel's `RefreshDatabase`, that prepares the test database from the schema file instead of running every migration.

### Changed

- `phema:dump` is faster on PostgreSQL, MySQL and MariaDB, and so is the automatic update after a migration. Columns and foreign keys are read for all tables at once, and of these three only MySQL and MariaDB still send a query for each table.
- MySQL and MariaDB write the same foreign key actions: `restrict` is left out on MySQL too, and MySQL writes `on delete no action` for the keys that need it on MariaDB. Schema files dumped from MySQL with such keys change once, and no longer carry `restrict` to PostgreSQL or SQLite.
- `phema:setup:fresh` now checks a schema file as `phema:dump` writes it before it drops anything, so what Phema would refuse, such as an SQL expression added to it, leaves the old tables in place. A file changed by hand beyond that form is loaded as before, with a warning.

### Fixed

- `phema:dump` and `phema:load` no longer stop when the connection sets `PDO::ATTR_ORACLE_NULLS` or `PDO::ATTR_CASE`, and `phema:setup` and `phema:setup:fresh` no longer fail to record migrations under `PDO::ATTR_ORACLE_NULLS`. The connection keeps its own values.
- On MySQL and MariaDB servers that ignore case in table names (`lower_case_table_names`), capitals in the connection prefix, the migrations table and the `ignore` setting now match. Before, a prefix with capitals gave a schema file without any table, the migrations table could be written into the file as a table, and `ignore` entries were not applied.
- On MySQL and MariaDB a foreign key could lose columns from the schema file without a message, or stop the dump, when its column names together were longer than `group_concat_max_len`.
- On MariaDB 12, where two tables may have a foreign key of the same name, such keys came out twice or stopped the dump with Laravel 12 and early Laravel 13 releases.
- On every engine, a foreign key on columns with a comma in their name was read as a key on other columns. With those columns ignored, the dump could write that key.
- On MariaDB, unique indexes `using hash` no longer load as btree indexes. A file that asks for a hash index where a foreign key has no other index to use now fails to load; before, such a file could load with that index as btree.
- On MariaDB, a schema file now loads where a foreign key with `on update cascade`, from a column that is not null to one that is nullable, needs `on delete no action`. `phema:dump` writes that action for such keys.

## [0.2.0] - 2026-12-31

### Changed

- Loading into MySQL and MariaDB is faster: each table is created together with its indexes and, where they have an index to use, its foreign keys. A file as `phema:dump` writes it loads into the same structure as before. A foreign key that cannot be verified after all tables exist fails the load, which then records no migrations.

## [0.1.0] - 2026-12-30

### Added

- `phema:dump` writes the database structure and the names of the run migrations to a PHP schema file, `database/schema.php`, on MySQL, MariaDB, PostgreSQL and SQLite.
- `phema:load` loads the schema file into an empty database and records its migrations.
- `phema:setup` sets up a new database from the schema file, creating it if you agree, and runs the pending migrations.
- `phema:setup:fresh` drops all tables and sets the database up again.
- The schema file is updated after migrations, by default in the local environment.
- The `ignore` setting leaves named tables, columns, indexes and other objects out of the schema file.

[Unreleased]: https://github.com/ellnix/phema/compare/v0.4.0...HEAD
[0.4.0]: https://github.com/ellnix/phema/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/ellnix/phema/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/ellnix/phema/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/ellnix/phema/releases/tag/v0.1.0
