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
 * - only the connection's current schema is read;
 * - tables are keyed by their name without the connection prefix, and tables
 *   that do not carry the prefix are left out;
 * - objects owned by an extension are left out;
 * - a failed catalog query throws, and is never taken to mean "not present".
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
     * form is not returned here but reported by problems().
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
     * Foreign key facts that Laravel does not report. Keys are matched against
     * the names from Schema::getForeignKeys(), which keep the engine's case.
     * A key without a name (SQLite) has no facts.
     *
     * @return array<string, array<string, array{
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
     * Tables that an extension owns, for callers of Schema::getTables(), which
     * lists them on Laravel 12: the reader skips them, and the loader's guard
     * does not let them block a load. Empty on engines without extensions.
     *
     * Unlike the other methods, this returns each name as Schema::getTables()
     * gives it, with any connection prefix.
     *
     * @return list<string>
     */
    public function extensionTables(Connection $connection): array;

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
     * Foreign keys into another schema or an unprefixed table are the reader's
     * to report, so they are left out here.
     *
     * Each problem has a key of its own; see Problem. Nothing is filtered by
     * the "ignore" config here.
     *
     * @return list<Problem>
     */
    public function problems(Connection $connection): array;
}
