<?php

declare(strict_types=1);

namespace Phema\Read;

use Illuminate\Database\Connection;
use Phema\Model\Index;
use Phema\Model\Problem;

/**
 * Reads what Laravel's Schema::get*() methods do not tell.
 *
 * Every implementation guarantees that:
 * - only the connection's current schema is read (tables in other schemas of
 *   the search path are the reader's to report). On PostgreSQL that is the
 *   server's current_schema(), where Schema::create() puts tables, and the
 *   reader, the inspectors and the loader's guard all use it: Laravel's
 *   getCurrentSchemaName() may name a search path entry that does not exist.
 *   Where current_schema() is null, dumping and loading stop with an error;
 * - tables are keyed by their name without the connection prefix, and tables
 *   that do not carry the prefix are left out;
 * - objects owned by an extension are left out;
 * - a failed catalog query throws, and is never taken to mean "not present".
 *
 * An instance serves one dump: it may remember what it has read.
 *
 * The three *Facts() methods correct what Laravel reports, all by one rule: a
 * key that is present replaces Laravel's value, also when it is null, and an
 * absent key leaves it alone. A value is in the form its model documents.
 */
interface Inspector
{
    /**
     * Every index of every table, including the primary key, also where the
     * engine keeps no index object for it. An index with no exact builder
     * form is not returned here but reported by problems(). The name of a
     * primary key is always "primary", and problems about it are of kind
     * "primary"; see Problem.
     *
     * @return array<string, list<Index>> By table name.
     */
    public function indexes(Connection $connection): array;

    /**
     * Column facts that Laravel hides or gets wrong. Laravel reports defaults
     * and collations in engine-specific ways, so "default" with
     * "defaultIsExpression", and "collation", are required for every column
     * for which Laravel reports one. "type" is only for MariaDB's JSON.
     *
     * @return array<string, array<string, array{
     *     type?: string,
     *     default?: ?string,
     *     defaultIsExpression?: bool,
     *     autoIncrement?: bool,
     *     generated?: ?string,
     *     stored?: bool,
     *     identity?: 'always'|'by default'|null,
     *     collation?: ?string,
     *     srid?: ?int,
     *     onUpdate?: ?string,
     *     invisible?: bool,
     *     enum?: ?list<string>,
     * }>> By table name, then column name.
     */
    public function columnFacts(Connection $connection): array;

    /**
     * Foreign key facts that Laravel hides or gets wrong. Keys are matched
     * against the names from Schema::getForeignKeys(), which keep the engine's
     * case. A key without a name (SQLite) has no facts.
     *
     * The reader turns Laravel's "no action" into null. A MariaDB server
     * reports an unwritten action as "restrict", and can report "restrict" as
     * "no action" for a key added while foreign key checks were off. InnoDB
     * treats the two alike, so there the MySQL inspector supplies "onUpdate"
     * and "onDelete" for every key, with null for both, except "no action" on
     * delete where the server could not add the key without it. On MySQL
     * "restrict" is what was written and stands. The inspector tells the servers
     * apart with $connection->isMaria(), since MariaDB can be behind the mysql
     * driver.
     *
     * @return array<string, array<string, array{
     *     onUpdate?: 'cascade'|'restrict'|'set null'|'set default'|'no action'|null,
     *     onDelete?: 'cascade'|'restrict'|'set null'|'set default'|'no action'|null,
     *     deferrable?: 'immediate'|'deferred'|null,
     *     notValid?: bool,
     * }>> By table name, then constraint name.
     */
    public function foreignKeyFacts(Connection $connection): array;

    /**
     * Table facts that Laravel hides or gets wrong. "engine" and "collation"
     * must be null when they equal what the loader produces anyway: the
     * connection config's value, else the database default. Only the inspector
     * compares, so both are required wherever Laravel reports a value.
     *
     * @return array<string, array{
     *     comment?: ?string,
     *     engine?: ?string,
     *     collation?: ?string,
     * }> By table name.
     */
    public function tableFacts(Connection $connection): array;

    /**
     * Everything present that the model cannot hold. This is what stops a
     * dump from losing something silently, so the implementer guarantees that
     * it reports every table option, column attribute, index feature,
     * constraint and object kind that it does not hand over in the model,
     * including:
     * - a builder feature the model has no field for;
     * - a whole object kind, such as views, triggers and check constraints;
     * - any kind or keyword it does not recognise: unknown means problem.
     *
     * Objects that belong to no table (views, functions, types, sequences)
     * are reported whatever their prefix, with their name verbatim. Foreign
     * keys into another schema or an unprefixed table are the reader's to
     * report, so they are left out here.
     *
     * Each problem has a key of its own; see Problem. Nothing is filtered by
     * the "ignore" config here.
     *
     * @return list<Problem>
     */
    public function problems(Connection $connection): array;
}
