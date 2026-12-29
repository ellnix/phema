# Changelog

All notable changes to `ellnix/phema` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Load a PHP schema into an empty database with `phema:load`.
- Record loaded migrations so later migration runs continue from the correct batch.
- `phema:dump` writes the database structure to a PHP schema file (SQLite).
- The schema file is updated after migrations, by default in the local environment.
- MySQL and MariaDB support for `phema:dump` (#7).
