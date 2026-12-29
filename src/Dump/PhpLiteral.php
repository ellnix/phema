<?php

declare(strict_types=1);

namespace Phema\Dump;

/**
 * Writes the only PHP literals allowed in a schema file.
 */
final readonly class PhpLiteral
{
    /**
     * @param  scalar|list<scalar>|null  $value
     */
    public function export(array|bool|float|int|string|null $value): string
    {
        if (is_array($value)) {
            return '['.implode(', ', array_map($this->export(...), $value)).']';
        }

        if ($value === null) {
            return 'null';
        }

        if (! is_string($value)) {
            return var_export($value, true);
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $value) !== 1) {
            return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
        }

        $escaped = '';

        foreach (str_split($value) as $byte) {
            $ordinal = ord($byte);
            $escaped .= match (true) {
                $byte === "\n" => '\\n',
                $byte === "\r" => '\\r',
                $byte === "\t" => '\\t',
                $ordinal < 32 || $ordinal === 127 => sprintf('\\x%02X', $ordinal),
                $byte === '\\' => '\\\\',
                $byte === '"' => '\\"',
                $byte === '$' => '\\$',
                default => $byte,
            };
        }

        return '"'.$escaped.'"';
    }
}
