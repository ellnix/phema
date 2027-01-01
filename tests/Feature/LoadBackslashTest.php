<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\PhemaSchema;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

/*
 * MySQL and MariaDB take a backslash in a quoted string for an escape, and
 * Laravel does not escape it everywhere. What the file says has to be stored.
 */

$plan = Engines::only('mysql', 'mariadb');

/** Loads a file with this definition() and returns why it was refused, or null. */
function backslashLoad(Connection $connection, Closure $definition): ?string
{
    $schema = new class($definition) extends PhemaSchema
    {
        public function __construct(private readonly Closure $definitions) {}

        public function definition(): void
        {
            ($this->definitions)();
        }

        public function migrations(): array
        {
            return [];
        }
    };

    try {
        app(Loader::class)->load($connection, $schema);
    } catch (LoadFailed $exception) {
        return $exception->getMessage();
    }

    return null;
}

/**
 * @param  Closure(Connection): void  $test
 */
function withBackslashDatabase(string $engine, Closure $test): void
{
    $database = TestDatabase::fresh($engine);

    try {
        $test(DB::connection($database->connection));
    } finally {
        TestDatabase::dropAll([$database]);
    }
}

// A file writes the quotes in these values doubled, as Laravel puts them between quotes as they are.
$values = [
    'before a letter that escapes' => ['a\\b'],
    'before "n"' => ['n\\n'],
    'two' => ['c\\\\d'],
    'at the end' => ['end\\'],
    'before a quote' => ["q\\'r"],
    'before "%"' => ['p\\%'],
];

foreach ($plan->run as $engine) {
    it("stores enum and set values with a backslash on {$engine} as the file has them", function (string $value, bool $default, bool $change) use ($engine) {
        withBackslashDatabase($engine, function (Connection $connection) use ($value, $default, $change) {
            if ($change) {
                $connection->getSchemaBuilder()->create('t', function (Blueprint $table) {
                    $table->integer('k');
                    $table->string('e', 60)->nullable();
                    $table->string('s', 60)->nullable();
                });
            }

            $columns = function (Blueprint $table) use ($value, $default, $change) {
                $written = str_replace("'", "''", $value);
                $definitions = [$table->enum('e', [$written, 'ok']), $table->set('s', [$written, 'ok'])];

                foreach ($definitions as $definition) {
                    $definition->nullable();

                    if ($default) {
                        $definition->default($value);
                    }

                    if ($change) {
                        $definition->change();
                    }
                }
            };
            $failure = backslashLoad($connection, fn () => $change
                ? Schema::table('t', $columns)
                : Schema::create('t', function (Blueprint $table) use ($columns) {
                    $table->integer('k');
                    $columns($table);
                }));

            expect($failure)->toBeNull();

            // By number, so that the server says what it stores.
            $connection->insert('insert into t (k, e, s) values (1, 1, 1)');
            $connection->table('t')->insert(['k' => 2, 'e' => $value, 's' => $value]);
            $connection->table('t')->insert(['k' => 3]);
            $rows = $connection->table('t')->orderBy('k')->get(['e', 's'])->map(fn (object $row): array => (array) $row)->all();
            $stored = ['e' => $value, 's' => $value];

            expect($rows)->toBe([$stored, $stored, $default ? $stored : ['e' => null, 's' => null]]);
        });
    })->with($values)->with(['without a default' => false, 'as the default' => true])->with(['new' => false, 'changed' => true]);

    it("stores comments with a backslash on {$engine} as the file has them", function (string $value, bool $change) use ($engine) {
        withBackslashDatabase($engine, function (Connection $connection) use ($value, $change) {
            if ($change) {
                $connection->getSchemaBuilder()->create('t', fn (Blueprint $table) => $table->integer('k'));
            }

            $failure = backslashLoad($connection, fn () => $change
                ? Schema::table('t', function (Blueprint $table) use ($value) {
                    $table->integer('k')->comment($value)->change();
                    $table->comment($value);
                })
                : Schema::create('t', function (Blueprint $table) use ($value) {
                    $table->integer('k')->comment($value);
                    $table->comment($value);
                }));
            $schema = $connection->getSchemaBuilder();

            expect($failure)->toBeNull()
                ->and($schema->getColumns('t')[0]['comment'])->toBe($value)
                ->and(array_column($schema->getTables($connection->getDatabaseName()), 'comment', 'name')['t'])->toBe($value);
        });
    })->with($values)->with(['new' => false, 'changed' => true]);

    // The backslash no longer escapes anything, so this quote would end the value.
    it("refuses an enum value whose quote only a backslash keeps in it on {$engine}", function () use ($engine) {
        withBackslashDatabase($engine, function (Connection $connection) {
            $failure = backslashLoad($connection, fn () => Schema::create('t', fn (Blueprint $table) => $table->enum('e', ["a\\'b"])));

            expect($failure)->toContain('[e] (allowed)')
                ->and($connection->getSchemaBuilder()->hasTable('t'))->toBeFalse();
        });
    });
}

foreach ($plan->run as $engine) {
    it("refuses a JSON path with a backslash on {$engine}", function (string $kind, string $key) use ($engine) {
        withBackslashDatabase($engine, function (Connection $connection) use ($kind, $key) {
            $failure = backslashLoad($connection, fn () => Schema::create('t', function (Blueprint $table) use ($kind, $key) {
                $table->json('j');
                $table->string('g')->nullable()->set($kind, "j->{$key}");
            }));

            expect($failure)->toContain("[g] ({$kind}) has a backslash")
                ->and($connection->getSchemaBuilder()->hasTable('t'))->toBeFalse();
        });
    })->with(['storedAsJson', 'virtualAsJson'])->with(['within a key' => 'a\\b', 'at its end' => 'a\\']);

    // What Laravel writes as SQL keeps its own escapes.
    it("loads an expression with a backslash given as a JSON column on {$engine}", function () use ($engine) {
        withBackslashDatabase($engine, function (Connection $connection) {
            $failure = backslashLoad($connection, fn () => Schema::create('t', function (Blueprint $table) {
                $table->integer('k');
                $table->string('g')->nullable()->set('storedAsJson', "'a\\\\b'");
            }));
            $connection->table('t')->insert(['k' => 1]);

            expect($failure)->toBeNull()
                ->and($connection->table('t')->value('g'))->toBe('a\\b');
        });
    });
}

foreach ($plan->skip as $engine => $reason) {
    it("stores backslashes on {$engine}")->skip($reason);
}
