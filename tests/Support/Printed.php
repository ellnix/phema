<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Phema\Model\Problem;
use Phema\Translate\Translation;

/**
 * A translation in a form that is short to assert on.
 */
final class Printed
{
    /**
     * @return array<string, list<string>> Lines such as "integer('id').autoIncrement()", by table, without "facts".
     */
    public static function tables(Translation $translation): array
    {
        $tables = [];

        foreach ($translation->tables as $table) {
            $tables[$table->name] = [];

            foreach ($table->lines as $line) {
                $calls = [];

                foreach ($line as $call) {
                    if ($call->method !== 'facts') {
                        $arguments = array_map(fn (mixed $argument): string => str_replace('"', "'", (string) json_encode($argument)), $call->arguments);
                        $calls[] = $call->method.'('.implode(', ', $arguments).')';
                    }
                }

                $tables[$table->name][] = implode('.', $calls);
            }
        }

        return $tables;
    }

    /**
     * @return list<string>
     */
    public static function problems(Translation $translation): array
    {
        return array_map(fn (Problem $problem): string => $problem->key(), $translation->problems);
    }
}
