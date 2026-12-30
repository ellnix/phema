<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Load\Loader;
use Phema\PhemaSchema;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

/*
 * The file's text must reach the server as it is. PDO's prepare() looks for
 * parameters in it, and before PHP 8.4 loses track of strings at a backslash.
 */
$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql');

foreach ($plan->skip as $engine => $reason) {
    it("loads text that looks like parameters on {$engine}")->skip($reason);
}

foreach ($plan->run as $engine) {
    it("loads text that looks like parameters on {$engine}", function () use ($engine) {
        $database = TestDatabase::fresh($engine, 'a');
        $schema = new class extends PhemaSchema
        {
            public const array TEXT = [
                'a:x' => '? :x ??',
                'b?' => '? :x ?? \\',
                'c\\' => 'after c \\ ? :y',
                'd ??:z' => 'x\\',
                "it's" => 'it\'s ? :x \\',
                'last' => '? :x ??',
            ];

            public function definition(): void
            {
                Schema::create('t', function (Blueprint $table) {
                    $table->integer('k');

                    foreach (self::TEXT as $name => $text) {
                        $table->string($name, 100)->default($text)->comment($text);
                    }

                    $table->enum('choice', ['?', ':x', '??'])->default('??');
                    $table->string('made', 100)->storedAs("case when k > 0 then '? :x ??' end")->nullable();
                    $table->comment('it\'s \\ ? :x ??');
                });
            }

            public function migrations(): array
            {
                return [];
            }
        };

        try {
            $connection = DB::connection($database->connection);
            app(Loader::class)->load($connection, $schema);
            $connection->table('t')->insert(['k' => 1]);
            $row = (array) $connection->table('t')->first();
            $columns = array_column($connection->getSchemaBuilder()->getColumns('t'), 'comment', 'name');

            expect($row)->toBe(['k' => 1, ...$schema::TEXT, 'choice' => '??', 'made' => '? :x ??']);

            // SQLite has no comments.
            if ($engine !== 'sqlite') {
                expect(array_intersect_key($columns, $schema::TEXT))->toBe($schema::TEXT)
                    ->and(array_column($connection->getSchemaBuilder()->getTables(), 'comment'))->toContain('it\'s \\ ? :x ??');
            }
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

if (! in_array('pgsql', $plan->run, true)) {
    return;
}

// The statements run through exec(), which would run whatever follows a string that ends early.
it('keeps a backslash before a quote inside its string on a server that reads it as an escape', function () {
    $database = TestDatabase::fresh('pgsql', 'a');
    $schema = new class extends PhemaSchema
    {
        public const string TEXT = 'a\\\'; create table injected (x integer); --';

        public function definition(): void
        {
            Schema::create('t', function (Blueprint $table) {
                $table->string('c')->default(self::TEXT)->comment(self::TEXT);
                $table->comment(self::TEXT);
            });
        }

        public function migrations(): array
        {
            return [];
        }
    };

    try {
        $connection = DB::connection($database->connection);
        $connection->statement('set standard_conforming_strings = off');
        app(Loader::class)->load($connection, $schema);
        $loaded = $connection->getSchemaBuilder();

        expect($loaded->hasTable('injected'))->toBeFalse()
            ->and($loaded->getColumns('t')[0]['comment'])->toBe($schema::TEXT)
            ->and($connection->scalar('show standard_conforming_strings'))->toBe('off');
    } finally {
        TestDatabase::dropAll([$database]);
    }
});
