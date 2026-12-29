<?php

declare(strict_types=1);

namespace Phema\Read;

/**
 * What only the text of a CREATE TABLE statement tells.
 *
 * This is no SQL parser. It walks the clauses it knows and collects every
 * other word, so anything it does not understand stops the dump.
 *
 * @phpstan-type Column array{collation: ?string, generated: ?string, enum: ?list<string>, groupedDefault: bool}
 */
final class SqliteDefinition
{
    private const string TOKENS = <<<'REGEX'
    ~(?<space>\s+|--[^\n]*|/\*.*?(?:\*/|$))
    |(?<blob>[xX]'[^']*')
    |(?<string>'(?:[^']|'')*')
    |(?<quoted>"(?:[^"]|"")*"|`(?:[^`]|``)*`|\[[^\]]*\])
    |(?<number>(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?)
    |(?<word>[A-Za-z_\x80-\xff][A-Za-z0-9_$\x80-\xff]*)
    |(?<punct>.)~sx
    REGEX;

    /** @var list<Column> In the order of the column definitions. */
    public array $columns = [];

    /** @var array<int, ?string> The names of the checks that are not enums, null when unnamed, by position. */
    public array $checks = [];

    /** @var array<string, true> Words with no known meaning where they stand, in lower case. */
    public array $unknown = [];

    public bool $autoincrement = false;

    /** How many checks were seen, enums included: an unnamed one is known by its position. */
    private int $checkCount = 0;

    /** @var list<SqliteToken> The clause being walked. */
    private array $tokens = [];

    private int $at = 0;

    public static function parse(string $sql): self
    {
        $definition = new self;
        $definition->read($definition->columnList($sql));

        return $definition;
    }

    /**
     * The tokens between the outer parentheses; the table options after them
     * are read from the pragmas.
     *
     * @return list<SqliteToken>
     */
    private function columnList(string $sql): array
    {
        preg_match_all(self::TOKENS, $sql, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        $stack = [[]];
        $opened = [];

        foreach ($matches as $match) {
            foreach (['blob', 'string', 'quoted', 'number', 'word', 'punct'] as $kind) {
                [$text, $offset] = $match[$kind];

                if ($text === null) {
                    continue;
                }

                if ($kind === 'punct' && $text === '(') {
                    $stack[] = [];
                    $opened[] = $offset + 1;
                } elseif ($kind === 'punct' && $text === ')' && $opened !== []) {
                    $children = array_pop($stack);
                    $start = array_pop($opened);

                    if ($opened === []) {
                        return $children;
                    }

                    $stack[count($stack) - 1][] = new SqliteToken('group', substr($sql, $start, $offset - $start), $children);
                } else {
                    $stack[count($stack) - 1][] = new SqliteToken($kind, $text);
                }
            }
        }

        $this->unknown['('] = true;

        return [];
    }

    /**
     * @param  list<SqliteToken>  $tokens
     */
    private function read(array $tokens): void
    {
        $segment = [];

        foreach ([...$tokens, new SqliteToken('punct', ',')] as $token) {
            if (! $token->is('punct', ',')) {
                $segment[] = $token;

                continue;
            }

            if ($segment === []) {
                continue;
            }

            $this->tokens = $segment;
            $this->at = 0;
            $segment = [];

            if (in_array($this->peek(), ['constraint', 'primary', 'unique', 'check', 'foreign'], true)) {
                $this->tableConstraint();
            } else {
                $this->column();
            }
        }
    }

    private function column(): void
    {
        $this->at++; // The name.
        $column = ['collation' => null, 'generated' => null, 'enum' => null, 'groupedDefault' => false];
        $name = $this->tokens[0]->name();

        // The declared type: any words up to the first constraint, and its size.
        while ($this->at < count($this->tokens) && ! in_array($this->peek(), [
            'constraint', 'primary', 'not', 'null', 'unique', 'check', 'default', 'collate', 'references', 'generated', 'as',
        ], true)) {
            $this->at++;
        }

        $constraint = null;

        while ($this->at < count($this->tokens)) {
            $word = $this->take();

            switch ($word) {
                case 'constraint':
                    $constraint = $this->nextName();

                    continue 2;
                case 'primary':
                    $this->skip('key');

                    // A descending key has an index of its own, which the pragmas report.
                    if (! $this->skip('asc')) {
                        $this->skip('desc');
                    }
                    break;
                case 'autoincrement':
                    $this->autoincrement = true;
                    break;
                case 'not':
                    if (! $this->skip('null')) {
                        $this->unknown($word);
                    }
                    break;
                case 'null':
                case 'unique':
                    break;
                case 'check':
                    $column['enum'] = $this->check($constraint, $name) ?? $column['enum'];
                    break;
                case 'default':
                    if (! $this->skip('+')) {
                        $this->skip('-');
                    }

                    $column['groupedDefault'] = $this->kind() === 'group';
                    $this->at++;
                    break;
                case 'collate':
                    $column['collation'] = $this->nextName();
                    break;
                case 'generated':
                    $this->skip('always');
                    break;
                case 'as':
                    $column['generated'] = isset($this->tokens[$this->at]) ? $this->tokens[$this->at]->text : null;
                    $this->at++;

                    if (! $this->skip('stored')) {
                        $this->skip('virtual');
                    }
                    break;
                case 'references':
                    $this->references();
                    break;
                default:
                    $this->other($word);
            }

            $constraint = null;
        }

        $this->columns[] = $column;
    }

    private function tableConstraint(): void
    {
        $constraint = null;

        while ($this->at < count($this->tokens)) {
            $word = $this->take();

            switch ($word) {
                case 'constraint':
                    $constraint = $this->nextName();
                    break;
                case 'primary':
                case 'foreign':
                    $this->skip('key');
                    $this->indexedColumns();
                    break;
                case 'unique':
                    $this->indexedColumns();
                    break;
                case 'references':
                    $this->references();
                    break;
                case 'check':
                    // Laravel writes its enum checks on the column only.
                    $this->check($constraint, null);
                    break;
                default:
                    $this->other($word);
            }
        }
    }

    /** A list of indexed columns, whose order and collation the index pragmas tell. */
    private function indexedColumns(): void
    {
        foreach (isset($this->tokens[$this->at]) ? $this->tokens[$this->at]->children : [] as $token) {
            if ($token->keyword() === 'autoincrement') {
                $this->autoincrement = true;
            }
        }

        $this->at++;
    }

    private function references(): void
    {
        $this->at++; // The table.

        if ($this->kind() === 'group') {
            $this->at++;
        }

        while ($this->skip('on')) {
            if ($this->skip('conflict')) {
                $this->unknown('conflict');
                $this->at++;

                continue;
            }

            $event = $this->take();

            if (! in_array($event, ['delete', 'update'], true)) {
                $this->unknown($event);
            }

            $action = $this->take();

            if (in_array($action, ['set', 'no'], true)) {
                $this->at++;
            } elseif (! in_array($action, ['cascade', 'restrict'], true)) {
                $this->unknown($action);
            }
        }
    }

    /**
     * The values when this is a column's check in exactly the form Laravel
     * writes for an enum: "name" in ('a', 'b').
     *
     * @return ?list<string>
     */
    private function check(?string $constraint, ?string $column): ?array
    {
        $this->checkCount++;
        $expression = isset($this->tokens[$this->at]) ? $this->tokens[$this->at]->children : [];
        $this->at++;

        if ($constraint === null && $column !== null && count($expression) === 3
            && $expression[0]->is('quoted', '"'.str_replace('"', '""', $column).'"')
            && $expression[1]->keyword() === 'in') {
            $values = [];

            foreach ($expression[2]->children as $position => $token) {
                if ($position % 2 === 0 && $token->kind === 'string') {
                    $values[] = str_replace("''", "'", substr($token->text, 1, -1));
                } elseif ($position % 2 === 0 || ! $token->is('punct', ',')) {
                    $values = [];

                    break;
                }
            }

            if ($values !== []) {
                return $values;
            }
        }

        $this->checks[$this->checkCount - 1] = $constraint;

        return null;
    }

    /** A clause that is not one of the known ones. */
    private function other(string $word): void
    {
        if ($word === 'on' && $this->skip('conflict')) {
            $this->unknown('conflict');
            $this->at++;
        } elseif (in_array($word, ['deferrable', 'initially', 'match'], true)) {
            $this->unknown($word);
            $this->at += $word === 'deferrable' ? 0 : 1;
        } elseif ($word === 'not' && $this->skip('deferrable')) {
            $this->unknown('deferrable');
        } else {
            $this->unknown($word);
        }
    }

    private function unknown(string $word): void
    {
        $this->unknown[$word] = true;
    }

    /** The next word in lower case, or the next token's text. */
    private function peek(): string
    {
        return isset($this->tokens[$this->at]) ? $this->tokens[$this->at]->keyword() : '';
    }

    private function kind(): ?string
    {
        return isset($this->tokens[$this->at]) ? $this->tokens[$this->at]->kind : null;
    }

    private function take(): string
    {
        $word = $this->peek();
        $this->at++;

        return $word;
    }

    private function skip(string $word): bool
    {
        if ($this->peek() !== $word) {
            return false;
        }

        $this->at++;

        return true;
    }

    private function nextName(): string
    {
        $name = isset($this->tokens[$this->at]) ? $this->tokens[$this->at]->name() : '';
        $this->at++;

        return $name;
    }
}
