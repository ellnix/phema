<?php

declare(strict_types=1);

namespace Phema\Read;

/**
 * One SHOW CREATE TABLE statement, as a server writes it with an empty
 * sql_mode. It names what no catalog table lists.
 */
final readonly class MySqlDefinition
{
    /** A quoted string, a quoted name or a comment; matched together so that none is read inside another. */
    private const string TOKEN = '~\'(?:[^\'\\\\]|\'\'|\\\\.)*\'|`(?:[^`]|``)*`|/\*.*?\*/~s';

    /** Options of a column or key that the catalog reports, or that section 2.3 leaves out. */
    private const array KNOWN_COMMENTS = ['SRID', 'INVISIBLE', 'COLUMN_FORMAT', 'STORAGE', 'COMPRESSED', 'WITH PARSER'];

    public function __construct(
        private string $sql,
    ) {}

    /**
     * @return array<string, string> The definition of each column, by name.
     */
    public function columns(): array
    {
        return $this->named('/^  `((?:[^`]|``)*)` (.*?),?$/m');
    }

    /**
     * @return array<string, string> Each index by name, the primary key as "PRIMARY".
     */
    public function keys(): array
    {
        preg_match('/^  PRIMARY KEY (.*?),?$/m', $this->sql, $primary);

        return [
            ...($primary === [] ? [] : ['PRIMARY' => $primary[1]]),
            ...$this->named('/^  (?:(?:UNIQUE|FULLTEXT|SPATIAL|VECTOR) )?KEY `((?:[^`]|``)*)` (.*?),?$/m'),
        ];
    }

    /**
     * @return list<string> The names of the foreign keys.
     */
    public function foreignKeys(): array
    {
        return array_map(
            strval(...),
            array_keys($this->named('/^  CONSTRAINT `((?:[^`]|``)*)` FOREIGN KEY (.*?),?$/m')),
        );
    }

    /**
     * The literal default of a column as written: quoted or, beyond utf8mb3 on
     * MySQL, hexadecimal. Null when there is none.
     */
    public function literalDefault(string $column): ?string
    {
        $line = $this->columns()[$column] ?? '';
        preg_match_all(self::TOKEN, $line, $tokens, PREG_OFFSET_CAPTURE);
        $quoted = [];

        foreach ($tokens[0] as [$token, $at]) {
            $quoted[$at] = $token;
        }

        // Every DEFAULT that is not inside a string, such as in a comment.
        preg_match_all('/\bDEFAULT (0x[0-9A-F]+)?/', (string) preg_replace_callback(
            self::TOKEN,
            fn (array $match): string => str_repeat('_', strlen($match[0])),
            $line,
        ), $defaults, PREG_OFFSET_CAPTURE);

        foreach ($defaults[0] as $i => [$word, $at]) {
            $hex = $defaults[1][$i][0] ?? '';

            if ($hex !== '') {
                return $hex;
            }

            if (isset($quoted[$at + strlen($word)])) {
                return $quoted[$at + strlen($word)];
            }
        }

        return null;
    }

    public function hasDefault(string $column): bool
    {
        return preg_match('/\bDEFAULT\b/', $this->bare($this->columns()[$column] ?? '')) === 1;
    }

    /**
     * What a column or key definition carries that nothing else reports:
     * engine attributes, engine-defined options and whatever a newer server
     * writes into a versioned comment.
     *
     * @return list<string>
     */
    public function unknownOptions(string $line): array
    {
        $unknown = [];
        preg_match_all(self::TOKEN, $line, $tokens);

        foreach ($tokens[0] as $token) {
            if (str_starts_with($token, '/*')) {
                $body = (string) preg_replace('~^/\*M?!?\d*\s*|\s*\*/$~', '', $token);
                $known = array_filter(self::KNOWN_COMMENTS, fn (string $word): bool => str_starts_with($body, $word));

                if ($known === []) {
                    $unknown[] = $body;
                }
            }
        }

        // MariaDB writes an option an engine defines as `name`='value'.
        $written = (string) preg_replace_callback(
            self::TOKEN,
            fn (array $match): string => str_starts_with($match[0], '/*') ? '' : $match[0],
            $this->withoutStrings($line),
        );
        preg_match_all('/`((?:[^`]|``)*)`\s*=/', $written, $options);

        return [...$unknown, ...$options[1]];
    }

    /**
     * @return list<string> The names of the table options, lower case.
     */
    public function tableOptions(): array
    {
        if (preg_match('/^\) (.*)$/m', $this->sql, $match) !== 1) {
            return [];
        }

        $options = (string) preg_replace('~/\*M?!\d+\s*|\s*\*/~', ' ', $this->withoutStrings($match[1]));
        preg_match_all('/(`(?:[^`]|``)*`|\b[A-Z_]+(?: (?:CHARSET|DIRECTORY))?)=/', $options, $names);

        return array_map(fn (string $name): string => strtolower(trim($name, '`')), $names[1]);
    }

    public function hasParser(string $key): bool
    {
        preg_match_all(self::TOKEN, $this->keys()[$key] ?? '', $tokens);

        return array_filter($tokens[0], fn (string $token): bool => str_contains($token, 'WITH PARSER')
            && str_starts_with($token, '/*')) !== [];
    }

    public function contains(string $text): bool
    {
        return str_contains($this->sql, $text);
    }

    private function withoutStrings(string $line): string
    {
        return (string) preg_replace_callback(
            self::TOKEN,
            fn (array $match): string => $match[0][0] === "'" ? "''" : $match[0],
            $line,
        );
    }

    /** Only the keywords: no strings, names or comments. */
    private function bare(string $line): string
    {
        return (string) preg_replace(self::TOKEN, '_', $line);
    }

    /**
     * @return array<string, string>
     */
    private function named(string $pattern): array
    {
        preg_match_all($pattern, $this->sql, $matches, PREG_SET_ORDER);
        $named = [];

        foreach ($matches as $match) {
            $named[str_replace('``', '`', $match[1])] = $match[2];
        }

        return $named;
    }
}
