<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Phema\Model\Column;
use Phema\Model\ForeignKey;
use Phema\Model\Index;
use Phema\Model\Table;

/**
 * Builds models for tests, which then name only the properties they are about.
 */
final class Make
{
    /**
     * @param  'always'|'by default'|null  $identity
     * @param  ?list<string>  $enum
     */
    public static function column(
        string $name = 'title',
        string $type = 'varchar(255)',
        bool $nullable = false,
        ?string $default = null,
        bool $defaultIsExpression = false,
        bool $autoIncrement = false,
        ?string $identity = null,
        ?string $collation = null,
        ?string $comment = null,
        ?string $generated = null,
        bool $stored = false,
        ?string $onUpdate = null,
        bool $invisible = false,
        ?int $srid = null,
        ?array $enum = null,
    ): Column {
        return new Column(
            $name, $type, $nullable, $default, $defaultIsExpression, $autoIncrement, $identity,
            $collation, $comment, $generated, $stored, $onUpdate, $invisible, $srid, $enum,
        );
    }

    /**
     * @param  list<Column>  $columns
     * @param  list<Index>  $indexes
     * @param  list<ForeignKey>  $foreignKeys
     */
    public static function table(
        string $name = 'posts',
        array $columns = [],
        array $indexes = [],
        array $foreignKeys = [],
        ?string $comment = null,
        ?string $engine = null,
        ?string $collation = null,
    ): Table {
        return new Table($name, $columns, $indexes, $foreignKeys, $comment, $engine, $collation);
    }

    /**
     * @param  list<string>  $columns
     * @param  'primary'|'unique'|'index'|'fulltext'|'spatial'|'vector'  $kind
     * @param  'immediate'|'deferred'|null  $deferrable
     */
    public static function index(
        string $name = 'posts_title_index',
        array $columns = ['title'],
        string $kind = 'index',
        ?string $algorithm = null,
        ?string $language = null,
        bool $nullsNotDistinct = false,
        ?string $deferrable = null,
    ): Index {
        return new Index($name, $columns, $kind, $algorithm, $language, $nullsNotDistinct, $deferrable);
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $references
     * @param  'cascade'|'restrict'|'set null'|'set default'|'no action'|null  $onUpdate
     * @param  'cascade'|'restrict'|'set null'|'set default'|'no action'|null  $onDelete
     * @param  'immediate'|'deferred'|null  $deferrable
     */
    public static function foreignKey(
        ?string $name = 'posts_user_id_foreign',
        array $columns = ['user_id'],
        string $table = 'users',
        array $references = ['id'],
        ?string $onUpdate = null,
        ?string $onDelete = null,
        ?string $deferrable = null,
        bool $notValid = false,
    ): ForeignKey {
        return new ForeignKey($name, $columns, $table, $references, $onUpdate, $onDelete, $deferrable, $notValid);
    }
}
