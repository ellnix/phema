<?php

declare(strict_types=1);

namespace Phema\Dump;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Fluent;
use PhpToken;

/**
 * Whether a schema file has the shape SchemaPrinter writes, so that its
 * definition() can do nothing but define tables and may be run more than once.
 * It reads the tokens and knows only what a dump contains: whatever else it
 * meets makes the answer no.
 */
final class SchemaShape
{
    private const array IMPORTS = [
        'Illuminate\Database\Schema\Blueprint' => 'Blueprint',
        'Illuminate\Support\Facades\DB' => 'DB',
        'Illuminate\Support\Facades\Schema' => 'Schema',
        'Phema\PhemaSchema' => 'PhemaSchema',
    ];

    /** Those a "$table->" line can begin with. */
    private const array TABLE_METHODS = [
        'bigIncrements', 'bigInteger', 'binary', 'boolean', 'char', 'charset', 'collation', 'comment', 'computed', 'date',
        'dateTime', 'dateTimeTz', 'decimal', 'double', 'engine', 'enum', 'float', 'foreign', 'fullText',
        'geography', 'geometry', 'increments', 'index', 'integer', 'ipAddress', 'json', 'jsonb', 'longText',
        'macAddress', 'mediumIncrements', 'mediumInteger', 'mediumText', 'primary', 'set', 'smallIncrements',
        'smallInteger', 'spatialIndex', 'string', 'text', 'time', 'timeTz', 'timestamp', 'timestampTz',
        'tinyIncrements', 'tinyInteger', 'tinyText', 'tsvector', 'unique', 'unsignedBigInteger',
        'unsignedInteger', 'unsignedMediumInteger', 'unsignedSmallInteger', 'unsignedTinyInteger', 'uuid',
        'vector', 'vectorIndex', 'year',
    ];

    /**
     * Those that can follow. A definition takes any name as an attribute, but
     * some names are methods of its own, such as macro().
     */
    private const array MODIFIERS = [
        'always', 'autoIncrement', 'collation', 'comment', 'default', 'deferrable', 'generatedAs',
        'initiallyImmediate', 'invisible', 'language', 'notValid', 'nullable', 'nullsNotDistinct', 'on',
        'onDelete', 'onUpdate', 'persisted', 'references', 'storedAs', 'unsigned', 'useCurrent', 'useCurrentOnUpdate',
        'virtualAs',
    ];

    private int $at = 0;

    /** @var list<string> */
    private array $imported = [];

    /**
     * @param  list<PhpToken>  $tokens  Without whitespace and comments.
     */
    private function __construct(private readonly array $tokens) {}

    public static function matches(string $php): bool
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($php),
            static fn (PhpToken $token): bool => ! $token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));

        return (new self($tokens))->file();
    }

    private function file(): bool
    {
        // What require accepted begins with the opening tag, or does not go on as below.
        $this->at = 1;

        if ($this->accept('declare') && ! $this->sequence('(', 'strict_types', '=', '1', ')', ';')) {
            return false;
        }

        while ($this->accept('use')) {
            $name = self::IMPORTS[$this->next()] ?? null;

            if ($name === null || ! $this->accept(';')) {
                return false;
            }

            $this->imported[] = $name;
        }

        return $this->sequence('return', 'new', 'class', 'extends')
            && $this->import('PhemaSchema')
            && $this->sequence('{', 'public', 'function', 'definition', '(', ')', ':', 'void', '{')
            && $this->tables()
            && $this->sequence('public', 'function', 'migrations', '(', ')', ':', 'array', '{', 'return')
            && $this->migrations()
            && $this->sequence(';', '}', '}', ';')
            && $this->at === count($this->tokens);
    }

    /** Up to the end of definition(). */
    private function tables(): bool
    {
        while (! $this->accept('}')) {
            if (! $this->import('Schema')
                || ! $this->sequence('::', 'create', '(')
                || ! $this->string()
                || ! $this->sequence(',', 'function', '(')
                || ! $this->import('Blueprint')
                || ! $this->sequence('$table', ')')
                || ($this->accept(':') && ! $this->accept('void'))
                || ! $this->accept('{')) {
                return false;
            }

            while (! $this->accept('}')) {
                if (! $this->line()) {
                    return false;
                }
            }

            $this->accept(',');

            if (! $this->sequence(')', ';')) {
                return false;
            }
        }

        return true;
    }

    private function line(): bool
    {
        if (! $this->sequence('$table', '->')) {
            return false;
        }

        $method = $this->next();

        // A macro runs whatever it likes, where Laravel has no method of that name.
        if (! in_array($method, self::TABLE_METHODS, true) || Blueprint::hasMacro($method) || ! $this->arguments()) {
            return false;
        }

        while ($this->accept('->')) {
            $modifier = $this->next();

            if (! in_array($modifier, self::MODIFIERS, true) || Fluent::hasMacro($modifier) || ! $this->arguments()) {
                return false;
            }
        }

        return $this->accept(';');
    }

    private function arguments(): bool
    {
        return $this->accept('(') && $this->values(')', $this->value(...));
    }

    private function migrations(): bool
    {
        return $this->accept('[') && $this->values(']', $this->string(...));
    }

    /**
     * @param  callable(): bool  $value
     */
    private function values(string $end, callable $value): bool
    {
        while (! $this->accept($end)) {
            if (! $value() || (! $this->accept(',') && $this->peek() !== $end)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Only what evaluating cannot do anything: literals, and DB::raw() of one.
     */
    private function value(): bool
    {
        if ($this->accept('[')) {
            return $this->values(']', $this->value(...));
        }

        if ($this->peek() === 'DB') {
            return $this->import('DB')
                && $this->sequence('::', 'raw', '(')
                && ! DatabaseManager::hasMacro('raw')
                && $this->string()
                && $this->accept(')');
        }

        if ($this->string() || $this->accept('true') || $this->accept('false') || $this->accept('null') || $this->accept('NAN')) {
            return true;
        }

        $negative = $this->accept('-');

        if ($this->accept('INF')) {
            return true;
        }

        if (! (($this->tokens[$this->at] ?? null)?->is([T_LNUMBER, T_DNUMBER]) ?? false)) {
            return false;
        }

        $this->at++;

        // The smallest integer has no literal of its own.
        return ! ($negative && $this->accept('-')) || $this->accept('1');
    }

    private function string(): bool
    {
        if (! (($this->tokens[$this->at] ?? null)?->is(T_CONSTANT_ENCAPSED_STRING) ?? false)) {
            return false;
        }

        $this->at++;

        return true;
    }

    /** A class name that stands for the class the printer imports. */
    private function import(string $name): bool
    {
        return in_array($name, $this->imported, true) && $this->accept($name);
    }

    private function sequence(string ...$texts): bool
    {
        foreach ($texts as $text) {
            if (! $this->accept($text)) {
                return false;
            }
        }

        return true;
    }

    /** @phpstan-impure */
    private function accept(string $text): bool
    {
        if ($this->peek() !== $text) {
            return false;
        }

        $this->at++;

        return true;
    }

    private function next(): string
    {
        $text = $this->peek();
        $this->at++;

        return $text;
    }

    private function peek(): string
    {
        return isset($this->tokens[$this->at]) ? $this->tokens[$this->at]->text : '';
    }
}
