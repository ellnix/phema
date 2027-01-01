<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Fluent;
use Phema\Dump\SchemaShape;

/**
 * A file as phema:dump writes it, with the given lines in its one table.
 */
function shaped(string $lines = '$table->bigIncrements(\'id\');', string $around = '', string $before = ''): string
{
    return <<<PHP
        <?php

        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\DB;
        use Illuminate\Support\Facades\Schema;
        use Phema\PhemaSchema;
        {$before}

        return new class extends PhemaSchema
        {
            public function definition(): void
            {
                Schema::create('first', function (Blueprint \$table) {
                    {$lines}
                });
                {$around}
            }

            public function migrations(): array
            {
                return ['2024_01_01_000000_first'];
            }
        };
        PHP;
}

test('a dump of any released version or of the printer is recognised', function (string $file) {
    expect(SchemaShape::matches((string) file_get_contents($file)))->toBeTrue();
})->with(fn (): array => [
    ...glob(__DIR__.'/../Fixtures/Dumps/*/*.txt') ?: [],
    ...glob(__DIR__.'/../Fixtures/Printer/*.txt') ?: [],
    __DIR__.'/../Fixtures/load_schema.php',
]);

test('what a hand may add in the same form is recognised', function (string $lines) {
    expect(SchemaShape::matches(shaped($lines)))->toBeTrue();
})->with([
    'a computed column' => ['$table->computed(\'a\', \'([b]+(1))\')->persisted();'],
    'another column' => ['$table->string(\'name\', 100)->nullable()->default("a\n");'],
    'numbers' => ['$table->float(\'a\')->default(-1.5E+10); $table->float(\'b\')->default(-INF); $table->float(\'c\')->default(NAN);'],
    'the smallest integer' => ['$table->bigInteger(\'a\')->default(-9223372036854775807 - 1);'],
    'arrays and a trailing comma' => ['$table->enum(\'a\', [\'b\', \'c\',], );'],
    'raw SQL' => ['$table->text(\'a\')->default(DB::raw(\'lower(1)\'));'],
    'comments' => ["// mine\n/* too */ \$table->bigIncrements('id');"],
]);

test('anything else is not recognised', function (string $file) {
    expect(SchemaShape::matches($file))->toBeFalse();
})->with([
    'nothing' => [''],
    'no PHP' => ['text'],
    'text before the tag' => ['x'.shaped()],
    'a closing tag' => [shaped()."\n?>\n"],
    'code after the class' => [shaped()."\ndie();"],
    'a namespace' => [shaped(before: 'namespace App;')],
    'another import' => [shaped(before: 'use App\Models\User;')],
    'an alias' => [shaped(before: 'use Illuminate\Support\Facades\DB as Database;')],
    'a function import' => [shaped(before: 'use function Laravel\Prompts\confirm;')],
    'a statement before the class' => [shaped(before: 'require_once "tables.php";')],
    'Schema not imported' => [str_replace('use Illuminate\Support\Facades\Schema;', '', shaped())],
    'another method of the class' => [str_replace('public function migrations', 'public function __destruct() {} public function migrations', shaped())],
    'a property' => [str_replace("{\n    public function definition", "{\n    private int \$x = 0;\n    public function definition", shaped())],
    'a constructor argument' => [str_replace('new class extends', 'new class(die()) extends', shaped())],
    'code in migrations()' => [str_replace("['2024_01_01_000000_first']", '[time()]', shaped())],
    'require' => [shaped(around: "require __DIR__.'/tables.php';")],
    'require_once' => [shaped(around: "require_once __DIR__.'/tables.php';")],
    'a static guard' => [shaped(around: 'static $done = false; if ($done) { return; } $done = true;')],
    'a function' => [shaped(around: 'function helper() {}')],
    'a class' => [shaped(around: 'class Helper {}')],
    'another statement on the facade' => [shaped(around: 'Schema::disableForeignKeyConstraints();')],
    'another facade call' => [shaped(around: "Schema::table('first', function (Blueprint \$table) {});")],
    'a query' => [shaped(around: "DB::statement('select 1');")],
    'a transaction' => [shaped(around: 'DB::beginTransaction(); Schema::hasTable(\'first\');')],
    'another connection' => [shaped(around: "DB::connection('other')->transaction(fn () => null);")],
    'a built connection' => [shaped(around: "DB::build(['driver' => 'sqlite', 'database' => ':memory:']);")],
    'a purge' => [shaped(around: 'DB::purge();')],
    'raw PDO' => [shaped(around: "DB::getPdo()->exec('select 1');")],
    'a configured connection' => [shaped(around: "config(['database.connections.other' => []]);")],
    'a condition around a table' => [shaped(around: "if (true) { Schema::create('b', function (Blueprint \$table) {}); }")],
    'a schema on a connection' => [shaped(around: "Schema::connection('other')->create('b', function (Blueprint \$table) {});")],
    'a computed table name' => [str_replace("create('first'", "create(config('x')", shaped())],
    'another closure variable' => [str_replace('Blueprint $table)', 'Blueprint $other)', shaped())],
    'a closure that uses' => [str_replace('Blueprint $table)', 'Blueprint $table) use ($x)', shaped())],
    'a default argument' => [str_replace('Blueprint $table)', 'Blueprint $table = null)', shaped())],
    'another variable' => [shaped('$this->id();')],
    'a variable argument' => [shaped('$table->string($name);')],
    'an interpolated string' => [shaped('$table->string("a{$x}");')],
    'backticks' => [shaped('$table->string(`id`);')],
    'a heredoc' => [shaped("\$table->string(<<<'A'\nb\nA);")],
    'a function call argument' => [shaped('$table->string(time());')],
    'a constant' => [shaped('$table->string(PHP_EOL);')],
    'a class constant' => [shaped('$table->string(App\Models\User::NAME);')],
    'an object argument' => [shaped('$table->string(new Name);')],
    'a closure argument' => [shaped('$table->string(\'a\')->default(fn () => 1);')],
    'joined strings' => [shaped('$table->string(\'a\'.\'b\');')],
    'a sum' => [shaped('$table->string(\'a\', 1 + 1);')],
    'another DB method' => [shaped('$table->string(\'a\')->default(DB::scalar(\'select 1\'));')],
    'raw of a call' => [shaped('$table->string(\'a\')->default(DB::raw(time()));')],
    'an unknown table method' => [shaped('$table->money(\'a\');')],
    'a method a dump never writes' => [shaped('$table->id();')],
    'one that would run the blueprint' => [shaped('$table->build();')],
    'an unknown modifier' => [shaped('$table->string(\'a\')->constrained();')],
    'a modifier that is a method' => [shaped('$table->string(\'a\')->macro(\'x\', \'phpinfo\');')],
    'a property read' => [shaped('$table->engine = \'x\';')],
    'a static method' => [shaped('$table::macro(\'x\', \'phpinfo\');')],
]);

test('a macro in place of a modifier or a method of the table makes a file unrecognised', function () {
    $macros = new ReflectionProperty(Fluent::class, 'macros');
    $before = $macros->getValue();
    $blueprint = new ReflectionProperty(Blueprint::class, 'macros');
    $ownBefore = $blueprint->getValue();

    try {
        Fluent::macro('nullable', fn () => null);
        Blueprint::macro('text', fn () => null);

        expect(SchemaShape::matches(shaped('$table->string(\'a\')->nullable();')))->toBeFalse()
            ->and(SchemaShape::matches(shaped('$table->text(\'a\');')))->toBeFalse();
    } finally {
        $macros->setValue(null, $before);
        $blueprint->setValue(null, $ownBefore);
    }
});
