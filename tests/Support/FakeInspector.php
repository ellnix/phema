<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Database\Connection;
use Phema\Model\Index;
use Phema\Model\Problem;
use Phema\Read\Inspector;

/**
 * An inspector that finds what it is told to, and by default nothing.
 */
final class FakeInspector implements Inspector
{
    /**
     * @param  array<string, list<Index>>  $indexes
     * @param  array<string, array<string, array{type?: string, default?: ?string, defaultIsExpression?: bool, autoIncrement?: bool, generated?: ?string, stored?: bool, identity?: 'always'|'by default'|null, collation?: ?string, srid?: ?int, onUpdate?: ?string, invisible?: bool, enum?: ?list<string>}>>  $columnFacts
     * @param  array<string, array<string, array{onUpdate?: 'cascade'|'restrict'|'set null'|'set default'|'no action'|null, onDelete?: 'cascade'|'restrict'|'set null'|'set default'|'no action'|null, deferrable?: 'immediate'|'deferred'|null, notValid?: bool}>>  $foreignKeyFacts
     * @param  array<string, array{comment?: ?string, engine?: ?string, collation?: ?string}>  $tableFacts
     * @param  list<Problem>  $problems
     */
    public function __construct(
        private readonly array $indexes = [],
        private readonly array $columnFacts = [],
        private readonly array $foreignKeyFacts = [],
        private readonly array $tableFacts = [],
        private readonly array $problems = [],
    ) {}

    public function indexes(Connection $connection): array
    {
        return $this->indexes;
    }

    public function columnFacts(Connection $connection): array
    {
        return $this->columnFacts;
    }

    public function foreignKeyFacts(Connection $connection): array
    {
        return $this->foreignKeyFacts;
    }

    public function tableFacts(Connection $connection): array
    {
        return $this->tableFacts;
    }

    public function problems(Connection $connection): array
    {
        return $this->problems;
    }
}
