<?php

declare(strict_types=1);

namespace Phema\Dump;

use InvalidArgumentException;
use Phema\Translate\Call;
use Phema\Translate\Raw;
use Phema\Translate\Translation;

/**
 * Renders a translation without consulting its problems or any other state.
 */
final readonly class SchemaPrinter
{
    public function __construct(private PhpLiteral $literal) {}

    public function print(Translation $translation): string
    {
        $lines = ['<?php', ''];

        if ($translation->tables !== []) {
            $lines[] = 'use Illuminate\Database\Schema\Blueprint;';

            if ($this->usesRaw($translation)) {
                $lines[] = 'use Illuminate\Support\Facades\DB;';
            }

            $lines[] = 'use Illuminate\Support\Facades\Schema;';
        }

        array_push(
            $lines,
            'use Phema\PhemaSchema;',
            '',
            'return new class extends PhemaSchema',
            '{',
        );

        if ($translation->tables === []) {
            $lines[] = '    public function definition(): void {}';
        } else {
            array_push(
                $lines,
                '    public function definition(): void',
                '    {',
            );

            foreach ($translation->tables as $index => $table) {
                if ($index > 0) {
                    $lines[] = '';
                }

                if ($table->lines === []) {
                    $lines[] = '        Schema::create('.$this->literal->export($table->name).', function (Blueprint $table) {});';

                    continue;
                }

                $lines[] = '        Schema::create('.$this->literal->export($table->name).', function (Blueprint $table) {';

                foreach ($table->lines as $chain) {
                    $line = '            $table';

                    foreach ($chain as $call) {
                        $line .= '->'.$this->call($call);
                    }

                    $lines[] = $line.';';
                }

                $lines[] = '        });';
            }

            $lines[] = '    }';
        }

        array_push(
            $lines,
            '',
            '    public function migrations(): array',
            '    {',
        );

        if ($translation->migrations === []) {
            $lines[] = '        return [];';
        } else {
            $lines[] = '        return [';

            foreach ($translation->migrations as $migration) {
                $lines[] = '            '.$this->literal->export($migration).',';
            }

            $lines[] = '        ];';
        }

        array_push($lines, '    }', '};');

        return implode("\n", $lines)."\n";
    }

    private function call(Call $call): string
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/D', $call->method) !== 1) {
            throw new InvalidArgumentException('Schema builder method names must be valid PHP method names.');
        }

        $arguments = array_map(
            fn (array|bool|float|int|string|Raw|null $argument): string => $argument instanceof Raw
                ? 'DB::raw('.$this->literal->export($argument->sql).')'
                : $this->literal->export($argument),
            $call->arguments,
        );

        return $call->method.'('.implode(', ', $arguments).')';
    }

    private function usesRaw(Translation $translation): bool
    {
        foreach ($translation->tables as $table) {
            foreach ($table->lines as $chain) {
                foreach ($chain as $call) {
                    foreach ($call->arguments as $argument) {
                        if ($argument instanceof Raw) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }
}
