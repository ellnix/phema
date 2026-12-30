<?php

declare(strict_types=1);

namespace Phema\Read;

/**
 * One SHOW CREATE TABLE statement, as a server writes it with an empty
 * sql_mode. The catalogs are the source of the values; this is the proof that
 * a definition holds nothing else, so every clause in it must be a known one.
 */
final readonly class MySqlDefinition
{
    /** A quoted string, a quoted name or a comment; matched together so that none is read inside another. */
    private const string TOKEN = '~\'(?:[^\'\\\\]|\'\'|\\\\.)*\'|`(?:[^`]|``)*`|/\*.*?\*/~s';

    /** One value: a literal, a function call or a parenthesised expression, once strings and parentheses are emptied. */
    private const string VALUE = '[-!~]?(?:0x[0-9A-F]+|[\d.]+(?:e[+-]?\d+)?|(?:[bx]|_\w+ ?)?\'\'|\w*\(\)|\w+)';

    /** Every clause the catalogs or section 2.3 of the design account for. */
    private const array COLUMN_CLAUSES = [
        'CHARACTER SET \w+', 'COLLATE \w+', 'NOT NULL', 'NULL', 'SRID \d+', 'AUTO_INCREMENT', 'INVISIBLE',
        'DEFAULT '.self::VALUE, 'ON UPDATE current_timestamp(?:\(\))?', 'COMMENT \'\'', 'CHECK \(\)',
        'GENERATED ALWAYS AS (?:ROW (?:START|END)|\(\)(?: (?:VIRTUAL|STORED|PERSISTENT))?)',
        'WITHOUT SYSTEM VERSIONING', 'NOT SECONDARY', 'COMPRESSED',
        // InnoDB takes these and ignores them.
        'COLUMN_FORMAT \w+', 'STORAGE \w+',
    ];

    private const array KEY_CLAUSES = ['USING (?:BTREE|HASH)', 'KEY_BLOCK_SIZE=\d+', 'COMMENT \'\'', 'INVISIBLE', 'IGNORED'];

    private const array CONSTRAINT_CLAUSES = [
        'FOREIGN KEY \(\) REFERENCES `[^`]*`(?:\.`[^`]*`)? \(\)',
        'ON (?:DELETE|UPDATE) (?:CASCADE|RESTRICT|SET NULL|SET DEFAULT|NO ACTION)',
        'CHECK \(\)', '(?:NOT )?ENFORCED',
    ];

    private const array TABLE_CLAUSES = [
        'ENGINE=\w+', 'AUTO_INCREMENT=\d+', 'DEFAULT CHARSET=\w+', 'COLLATE=\w+', 'COMMENT=\'\'', 'WITH SYSTEM VERSIONING',
        // Storage, which is not preserved.
        'AUTOEXTEND_SIZE=\d+', 'TABLESPACE `[^`]*`', 'STORAGE \w+',
    ];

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

        // Not spread: that would renumber an index named like a number.
        return ($primary === [] ? [] : ['PRIMARY' => $primary[1]])
            + $this->named('/^  (?:(?:UNIQUE|FULLTEXT|SPATIAL|VECTOR) )?KEY `((?:[^`]|``)*)` (.*?),?$/m');
    }

    /**
     * @return array<string, string> Foreign keys and table checks, by name.
     */
    public function constraints(): array
    {
        return $this->named('/^  CONSTRAINT `((?:[^`]|``)*)` (.*?),?$/m');
    }

    public function isVector(string $key): bool
    {
        return str_contains($this->sql, '  VECTOR KEY `'.str_replace('`', '``', $key).'` (');
    }

    public function contains(string $text): bool
    {
        return str_contains($this->sql, $text);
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
        return preg_match('/\bDEFAULT\b/', (string) preg_replace(self::TOKEN, '_', $this->columns()[$column] ?? '')) === 1;
    }

    /**
     * @return list<string> What a column definition holds that nothing else reports.
     */
    public function unknownInColumn(string $line): array
    {
        // The type, which the catalog gives.
        $clauses = (string) preg_replace('/^\w+(?: ?\(\))?(?: unsigned)?(?: zerofill)?/', '', $this->skeleton($line));

        return $this->unknown($clauses, self::COLUMN_CLAUSES);
    }

    /**
     * @return list<string>
     */
    public function unknownInKey(string $line): array
    {
        return $this->unknown((string) preg_replace('/^\(\)/', '', $this->skeleton($line)), self::KEY_CLAUSES);
    }

    /**
     * @return list<string>
     */
    public function unknownInConstraint(string $line): array
    {
        return $this->unknown($this->skeleton($line), self::CONSTRAINT_CLAUSES);
    }

    /**
     * @param  list<string>  $listed  Options that information_schema lists, which are judged from there.
     * @return list<string> Names of the other ones, lower case.
     */
    public function unknownTableOptions(array $listed): array
    {
        preg_match('/^\) (.*)$/m', $this->sql, $match);
        $names = array_map(fn (string $name): string => preg_quote($name, '/'), $listed);
        $clauses = [...self::TABLE_CLAUSES, ...array_map(
            fn (string $name): string => "`?{$name}`?=(?:''|\\w+|\\(\\))",
            $names,
        )];

        return array_map(
            fn (string $option): string => strtolower(trim(explode('=', $option)[0], '` ')),
            // MariaDB comments out an option that no engine takes, and still lists it.
            $this->unknown($this->skeleton((string) preg_replace('~/\*(?!M?!)(.*?)\*/~', '$1', $match[1] ?? '')), $clauses),
        );
    }

    /**
     * @return list<string> Lines between the parentheses that are none of the known kinds.
     */
    public function unknownLines(): array
    {
        preg_match('/\A[^\n]*\n(.*?)^\)/ms', $this->sql, $body);
        $known = '/^  (?:`|PRIMARY KEY |(?:(?:UNIQUE|FULLTEXT|SPATIAL|VECTOR) )?KEY `|CONSTRAINT `|PERIOD FOR )/';

        return array_values(array_filter(
            explode("\n", trim($body[1] ?? '', "\n")),
            fn (string $line): bool => preg_match($known, $line) !== 1,
        ));
    }

    /**
     * Strings and parentheses emptied, and the comments a server runs opened,
     * which leaves the keywords and names.
     */
    private function skeleton(string $line): string
    {
        $line = (string) preg_replace_callback(
            self::TOKEN,
            fn (array $match): string => match (true) {
                $match[0][0] === "'" => "''",
                preg_match('~^/\*M?!\d*\s*(.*?)\s*\*/$~s', $match[0], $run) === 1 => $this->skeleton($run[1]),
                default => $match[0],
            },
            $line,
        );

        do {
            $line = (string) preg_replace('/\((?:[^()`]|`[^`]*`|\(\))+\)/', '()', $line, -1, $emptied);
        } while ($emptied > 0);

        return trim((string) preg_replace('/\s+/', ' ', $line));
    }

    /**
     * @param  list<string>  $known
     * @return list<string> What is left when every known clause is taken away.
     */
    private function unknown(string $clauses, array $known): array
    {
        $clauses = trim($clauses);
        $unknown = [];
        $pattern = '/^(?:'.implode('|', $known).')(?![\w=])\s*/i';

        while ($clauses !== '') {
            if (preg_match($pattern, $clauses, $match) === 1) {
                $taken = $match[0];
            } else {
                // One word, with its value if it has one, or a comment.
                $taken = preg_match('~^(?:/\*.*?\*/|[^\s=]+(?: DIRECTORY)?(?:\s*=\s*\S+)?)\s*~', $clauses, $match) === 1
                    ? $match[0]
                    : $clauses;
                $unknown[] = trim($taken);
            }

            $clauses = substr($clauses, strlen($taken));
        }

        return $unknown;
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
