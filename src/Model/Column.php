<?php

declare(strict_types=1);

namespace Phema\Model;

final readonly class Column
{
    /**
     * @param  string  $type  Exactly as the engine reports it, for example "varchar(255)" or "bigint unsigned".
     *                        The one exception is MariaDB's JSON, a longtext with a json_valid check: "json".
     * @param  ?string  $default  Null for none, and for the sequence behind an auto-increment column. A literal
     *                            is the value itself, without SQL quotes or casts; an expression is its SQL.
     * @param  bool  $autoIncrement  Counts up by what Laravel's autoIncrement() creates on this engine
     *                               (auto_increment, serial, SQL Server identity). False for a PostgreSQL
     *                               identity column, which $identity describes.
     * @param  'always'|'by default'|null  $identity
     * @param  ?string  $collation  Null when the column gets this collation from its table, database or type anyway.
     * @param  ?string  $generated  The expression as the engine reports it; null for an ordinary column.
     * @param  bool  $stored  Whether a generated column is stored; false for any other column.
     * @param  ?string  $onUpdate  The ON UPDATE expression, for example "CURRENT_TIMESTAMP(2)".
     * @param  ?list<string>  $enum  The allowed values of an enum or set column, unescaped; the type tells which.
     */
    public function __construct(
        public string $name,
        public string $type,
        public bool $nullable,
        public ?string $default,
        public bool $defaultIsExpression,
        public bool $autoIncrement,
        public ?string $identity,
        public ?string $collation,
        public ?string $comment,
        public ?string $generated,
        public bool $stored,
        public ?string $onUpdate,
        public bool $invisible,
        public ?int $srid,
        public ?array $enum,
    ) {}
}
