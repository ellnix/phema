<?php

declare(strict_types=1);

namespace Phema;

/**
 * Reads SQL as one engine's server splits it: strings, quoted names, comments
 * and the rest. An expression is copied from one database into the statements of
 * another, which may end a string elsewhere, so it is read as the receiver will.
 *
 * @phpstan-type Token array{kind: 'space'|'comment'|'string'|'quoted'|'blob'|'number'|'word'|'punct', text: string, offset: int, open: bool}
 */
final class SqlText
{
    private const string NUMBER = '~\G(?:0[xX][0-9a-fA-F_]++|(?:\d[\d_]*+(?:\.[\d_]*+)?|\.\d[\d_]*+)(?:[eE][+-]?\d[\d_]*+)?)~';

    private const string WORD = '~\G[A-Za-z_\x80-\xff][A-Za-z0-9_$\x80-\xff]*+~';

    /** SQL Server takes "1e" and "1e-" for whole numbers, so a sign there starts no comment. */
    private const string SQLSRV_NUMBER = '~\G(?:0[xX][0-9a-fA-F]*+|(?:\d++(?:\.\d*+)?|\.\d++)(?:[eE][+-]?\d*+)?)~';

    private const string SQLSRV_WORD = '~\G[A-Za-z_@#\x80-\xff][A-Za-z0-9_@#$\x80-\xff]*+~';

    private const string NON_ASCII = '/[^\x00-\x7F]/';

    /** SQL Server drops both from a string. */
    private const string CONTINUED_LINE = '/\\\\[\r\n]/';

    /** All but tab, line feed, vertical tab, form feed and carriage return; DEL included. */
    private const string CONTROL = '/[\x00-\x08\x0E-\x1F\x7F]/';

    /** SQLite does not take a vertical tab for a space either. */
    private const string SQLITE_CONTROL = '/[\x00-\x08\x0B\x0E-\x1F\x7F]/';

    private const array DRIVERS = ['mysql', 'mariadb', 'pgsql', 'sqlite', 'sqlsrv'];

    /**
     * Why the text could reach beyond the place it is copied to, or null when
     * it is confined to it. In doubt it is not.
     */
    public static function refusal(string $sql, string $driver): ?string
    {
        if (! in_array($driver, self::DRIVERS, true)) {
            return "cannot be checked for the [{$driver}] driver";
        }

        $mysql = $driver === 'mysql' || $driver === 'mariadb';

        if (! $mysql && str_contains($sql, "\0")) {
            return 'has a NUL byte, where the statement would be cut off';
        }

        // In another encoding a byte could take the following quote or backslash with it.
        if (preg_match('//u', $sql) !== 1) {
            return 'has bytes that are not UTF-8';
        }
        // What closes each parenthesis, and on PostgreSQL each bracket, that is open.
        $closers = [];
        $escapeString = false;
        $previous = null;

        foreach (self::tokens($sql, $driver) as ['kind' => $kind, 'text' => $text, 'offset' => $offset, 'open' => $open]) {
            if ($open) {
                return match ($kind) {
                    'comment' => 'leaves a comment open',
                    'quoted' => 'leaves a quoted name open, or one that reads differently with ANSI_QUOTES',
                    default => 'leaves a string open',
                };
            }

            if ($driver === 'sqlsrv') {
                $national = $previous !== null && $previous['text'] === 'N' && $previous['offset'] === $offset - 1;
                $reason = self::sqlServerRefusal($kind, $text, $national);

                if ($reason !== null) {
                    return $reason;
                }

                $previous = ['text' => $text, 'offset' => $offset];
            }

            // Servers disagree about these, and with this reader, on what they are.
            if (($kind === 'space' || $kind === 'punct') && preg_match($driver === 'sqlite' ? self::SQLITE_CONTROL : self::CONTROL, $text) === 1) {
                return 'has a control character outside a string';
            }

            // SQLite takes a byte order mark for a space.
            if ($driver === 'sqlite' && $kind === 'word' && str_contains($text, "\u{FEFF}")) {
                return 'has a byte order mark outside a string';
            }

            if ($kind === 'space') {
                continue;
            }

            if ($kind === 'comment') {
                // The server runs what these hold.
                if ($mysql && preg_match('~^/\*M?!~', $text) === 1) {
                    return 'has a comment that the server runs';
                }

                continue;
            }

            // PostgreSQL continues an escape string into the next one.
            if ($escapeString && $kind === 'string') {
                return 'has a string continued from an escape string';
            }

            $escapeString = $driver === 'pgsql' && $kind === 'string' && strcasecmp($text[0], 'e') === 0;

            // SQLite reads "$name(...)", and the same after "@", ":" or "#", as one variable,
            // whatever the parentheses hold.
            if ($driver === 'sqlite' && $kind === 'punct' && in_array($text, ['$', '@', ':', '#'], true)) {
                return "has a \"{$text}\" outside a string";
            }

            // With MariaDB's MSSQL mode "[...]" is a name, in which a parenthesis is a letter.
            if ($mysql && $kind === 'punct' && ($text === '[' || $text === ']')) {
                return "has a \"{$text}\" outside a string";
            }

            if ($kind !== 'punct') {
                continue;
            }

            if ($text === '(') {
                $closers[] = ')';
            } elseif ($text === '[' && $driver === 'pgsql') {
                $closers[] = ']';
            } elseif ($text === ')' || ($text === ']' && $driver === 'pgsql')) {
                if (array_pop($closers) !== $text) {
                    return 'closes a parenthesis or bracket that it did not open';
                }
            } elseif ($text === ';') {
                return 'has a ";" outside a string';
            } elseif ($text === ',' && $closers === []) {
                return 'has a "," outside parentheses';
            }
        }

        return $closers === [] ? null : 'leaves a parenthesis or bracket open';
    }

    /**
     * What SQL Server would change or read elsewhere, whatever the parentheses say.
     */
    private static function sqlServerRefusal(string $kind, string $text, bool $national): ?string
    {
        if ($kind === 'string') {
            if (preg_match(self::CONTINUED_LINE, $text) === 1) {
                return 'has a backslash before a line break in a string, where both would be lost';
            }

            // It passes through the code page of the database, which may lack them.
            return ! $national && preg_match(self::NON_ASCII, $text) === 1
                ? 'has a non-ASCII character in a string without N' : null;
        }

        if ($kind === 'quoted') {
            return null;
        }

        // The server takes some of them for spaces.
        if (preg_match(self::NON_ASCII, $text) === 1) {
            return 'has a non-ASCII character outside a string';
        }

        // Braces are ODBC's escapes, and "$-" is a number.
        return $kind === 'punct' && in_array($text, ['\\', '{', '}', '$'], true) ? "has a \"{$text}\" outside a string" : null;
    }

    /**
     * Whether a default may be written without parentheses: it is already one
     * parenthesised group, or a single literal or keyword. Comments aside.
     */
    public static function isBareDefault(string $sql, string $driver): bool
    {
        $mysql = $driver === 'mysql' || $driver === 'mariadb';

        // MySQL stores the parenthesised form of these as another default.
        if ($mysql && preg_match('/^\s*(?:current_timestamp|now)\s*(?:\(\d*\))?\s*$/iD', $sql) === 1) {
            return true;
        }

        $tokens = array_values(array_filter(
            self::tokens($sql, $driver),
            fn (array $token): bool => $token['kind'] !== 'space' && $token['kind'] !== 'comment',
        ));
        $kinds = array_column($tokens, 'kind');
        $first = $tokens[0]['text'] ?? '';

        // SQLite takes a word or quoted name that stands alone for a string, and in parentheses for a
        // column. One token cannot say more than a value.
        if ($driver === 'sqlite' && ($kinds === ['word'] || $kinds === ['quoted'])) {
            return true;
        }

        if ($first === '(') {
            $depth = 0;

            foreach ($tokens as $position => ['kind' => $kind, 'text' => $text]) {
                $depth += $kind === 'punct' ? match ($text) {
                    '(' => 1,
                    ')' => -1,
                    default => 0,
                } : 0;

                if ($depth === 0) {
                    return $position === count($tokens) - 1;
                }
            }

            return false;
        }

        return match (true) {
            $kinds === ['number'], $kinds === ['string'], $kinds === ['blob'] => true,
            $kinds === ['punct', 'number'] => $first === '-' || $first === '+',
            $kinds === ['word'] => in_array(strtolower($first), [
                'null', 'true', 'false', 'current_timestamp', 'current_date', 'current_time', 'localtime', 'localtimestamp',
            ], true),
            // b'101', x'ff' and _utf8mb4'text', written together.
            $kinds === ['word', 'string'] => $tokens[1]['offset'] === $tokens[0]['offset'] + strlen($first)
                && preg_match('/^(?:[bxn]|_\w+)$/iD', $first) === 1,
            default => false,
        };
    }

    /**
     * Whether a value that is written between quotes as it is stays one string.
     */
    public static function quotes(string $value, string $driver): bool
    {
        $literal = "'{$value}'";

        // MySQL and MariaDB get a statement with its length; the others stop at a NUL.
        if (! in_array($driver, self::DRIVERS, true) || (str_contains($value, "\0") && $driver !== 'mysql' && $driver !== 'mariadb')
            || ($driver === 'sqlsrv' && preg_match(self::CONTINUED_LINE, $value) === 1)) {
            return false;
        }

        $tokens = self::tokens($literal, $driver);

        return count($tokens) === 1 && $tokens[0]['kind'] === 'string' && ! $tokens[0]['open'] && $tokens[0]['text'] === $literal;
    }

    /**
     * Whether a name that is written without escaping is nothing but a name.
     */
    public static function isName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9_.@-]++$/D', $name) === 1;
    }

    /**
     * "open" marks what does not end within the text, and what two settings of
     * one server would end in different places.
     *
     * @return list<Token>
     */
    public static function tokens(string $sql, string $driver): array
    {
        $mysql = $driver === 'mysql' || $driver === 'mariadb';
        $tokens = [];
        $length = strlen($sql);

        for ($at = 0; $at < $length; $at = $end) {
            $char = $sql[$at];
            $next = $sql[$at + 1] ?? '';
            $open = false;

            if (str_contains(" \t\n\r\f\v", $char)) {
                $kind = 'space';
                $end = $at + strspn($sql, " \t\n\r\f\v", $at);
            } elseif (($mysql && $char === '#')
                || ($char === '-' && $next === '-' && (! $mysql || self::startsMySqlComment($sql[$at + 2] ?? ' ')))) {
                $kind = 'comment';
                $end = $at + strcspn($sql, $driver === 'pgsql' || $driver === 'sqlsrv' ? "\r\n" : "\n", $at);
                $open = $end === $length;
            } elseif ($char === '/' && $next === '*') {
                $kind = 'comment';
                [$end, $open] = self::blockComment($sql, $at, nests: $driver === 'pgsql' || $driver === 'sqlsrv');
            } elseif ($char === "'") {
                $kind = 'string';
                [$end, $open] = self::enclosed($sql, $at + 1, "'", escapes: $mysql);
            } elseif ($char === '"') {
                $kind = 'quoted';
                [$end, $open] = self::enclosed($sql, $at + 1, '"', escapes: false);

                // On MySQL a string, or with ANSI_QUOTES a name.
                if ($mysql && self::enclosed($sql, $at + 1, '"', escapes: true) !== [$end, $open]) {
                    [$end, $open] = [$length, true];
                }
            } elseif ($char === '`' && ($mysql || $driver === 'sqlite')) {
                $kind = 'quoted';
                [$end, $open] = self::enclosed($sql, $at + 1, '`', escapes: false);
            } elseif ($char === '[' && $driver === 'sqlsrv') {
                $kind = 'quoted';
                [$end, $open] = self::enclosed($sql, $at + 1, ']', escapes: false);
            } elseif ($char === '[' && $driver === 'sqlite') {
                $kind = 'quoted';
                $close = strpos($sql, ']', $at + 1);
                [$end, $open] = $close === false ? [$length, true] : [$close + 1, false];
            } elseif ($char === '$' && $driver === 'pgsql' && preg_match('~\G\$(?:[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+)?\$~', $sql, $tag, 0, $at) === 1) {
                $kind = 'string';
                $close = strpos($sql, $tag[0], $at + strlen($tag[0]));
                [$end, $open] = $close === false ? [$length, true] : [$close + strlen($tag[0]), false];
            } elseif ($driver === 'pgsql' && ($char === 'e' || $char === 'E') && $next === "'") {
                $kind = 'string';
                [$end, $open] = self::enclosed($sql, $at + 2, "'", escapes: true);
            } elseif ($driver === 'sqlite' && ($char === 'x' || $char === 'X') && $next === "'" && ($close = strpos($sql, "'", $at + 2)) !== false) {
                $kind = 'blob';
                $end = $close + 1;
            } elseif (preg_match($driver === 'sqlsrv' ? self::SQLSRV_NUMBER : self::NUMBER, $sql, $match, 0, $at) === 1) {
                $kind = 'number';
                $end = $at + strlen($match[0]);
            } elseif (preg_match($driver === 'sqlsrv' ? self::SQLSRV_WORD : self::WORD, $sql, $match, 0, $at) === 1) {
                $kind = 'word';
                $end = $at + strlen($match[0]);
            } else {
                $kind = 'punct';
                $end = $at + 1;
            }

            $tokens[] = ['kind' => $kind, 'text' => substr($sql, $at, $end - $at), 'offset' => $at, 'open' => $open];
        }

        return $tokens;
    }

    /**
     * After "--", MySQL and MariaDB want a space, a control character or DEL,
     * and NUL is none of them.
     */
    private static function startsMySqlComment(string $next): bool
    {
        return ($next > "\0" && $next <= ' ') || $next === "\x7F";
    }

    /**
     * @return array{int, bool} Where it ends, and whether it is still open there.
     */
    private static function blockComment(string $sql, int $at, bool $nests): array
    {
        $depth = 1;

        for ($at += 2; $depth > 0; $at += 2) {
            $close = strpos($sql, '*/', $at);

            if ($close === false) {
                return [strlen($sql), true];
            }

            $inner = $nests ? strpos($sql, '/*', $at) : false;

            if ($inner !== false && $inner < $close) {
                [$at, $depth] = [$inner, $depth + 1];
            } else {
                [$at, $depth] = [$close, $depth - 1];
            }
        }

        return [$at, false];
    }

    /**
     * Past the closing quote; a doubled one stands for itself.
     *
     * @return array{int, bool} Where it ends, and whether it is still open there.
     */
    private static function enclosed(string $sql, int $at, string $quote, bool $escapes): array
    {
        $length = strlen($sql);

        while ($at < $length) {
            $at += strcspn($sql, $escapes ? "{$quote}\\" : $quote, $at);

            if ($at >= $length) {
                break;
            }

            if ($sql[$at] === '\\' || ($sql[$at + 1] ?? '') === $quote) {
                $at += 2;
            } else {
                return [$at + 1, false];
            }
        }

        return [$length, true];
    }
}
