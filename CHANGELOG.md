# Changelog

All notable changes to `ellnix/phema` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed

- `phema:dump` is faster on PostgreSQL, MySQL and MariaDB, and so is the automatic update after a migration. Columns and foreign keys are read for all tables at once, and of these three only MySQL and MariaDB still send a query for each table. The schema file is the same as before.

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

[Unreleased]: https://github.com/ellnix/phema/compare/v0.2.0...HEAD
[0.2.0]: https://github.com/ellnix/phema/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/ellnix/phema/releases/tag/v0.1.0
