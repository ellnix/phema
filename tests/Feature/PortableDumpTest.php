<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Dump\SchemaFile;
use Phema\Load\Loader;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

/*
 * Ordinary migrations on SQLite, dumped, must load on every other engine.
 */
$plan = Engines::only('mysql', 'mariadb', 'pgsql');

foreach ($plan->run as $engine) {
    it("loads a SQLite dump on {$engine}", function () use ($engine) {
        $databases = [];
        $path = sys_get_temp_dir().'/'.Engines::databaseName('a').'.portable.php';

        try {
            $source = $databases[] = TestDatabase::fresh('sqlite', 'a');
            $target = $databases[] = TestDatabase::fresh($engine, 'b');
            config(['phema.schema_file' => $path, 'phema.dumps_enabled' => true]);
            $schema = Schema::connection($source->connection);
            $schema->create('users', function (Blueprint $table): void {
                $table->id();
                $table->string('email')->unique();
                $table->string('name', 100)->default("O'Brien");
                $table->boolean('active')->default(true);
                $table->enum('role', ['admin', 'member'])->default('member');
                $table->timestamps();
            });
            $schema->create('posts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('parent_id')->nullable();
                $table->string('title');
                $table->text('body')->nullable();
                $table->decimal('price', 12, 4)->default(0);
                $table->date('day')->nullable();
                $table->time('at')->nullable();
                $table->dateTime('published_at')->useCurrent();
                $table->float('score')->nullable();
                $table->binary('raw')->nullable();
                $table->index(['title', 'day']);
                $table->foreign('parent_id')->references('id')->on('posts')->nullOnDelete();
            });

            expect(Artisan::call('phema:dump', ['--database' => $source->connection]))->toBe(0);

            app(Loader::class)->load(DB::connection($target->connection), app(SchemaFile::class)->load());

            $loaded = Schema::connection($target->connection);

            // SQLite has forgotten the precision; the file takes one that holds ordinary values.
            $price = collect($loaded->getColumns('posts'))->firstWhere('name', 'price');
            expect(data_get($price, 'type'))->toMatch('/^(decimal|numeric)\(38,10\)$/');

            expect($loaded->getColumnListing('users'))->toBe($schema->getColumnListing('users'))
                ->and($loaded->getColumnListing('posts'))->toBe($schema->getColumnListing('posts'))
                ->and($loaded->getForeignKeys('posts'))->toHaveCount(2)
                // MySQL adds an index for a foreign key that has none.
                ->and(array_udiff(
                    array_column($schema->getIndexes('posts'), 'columns'),
                    array_column($loaded->getIndexes('posts'), 'columns'),
                    fn (array $a, array $b): int => $a <=> $b,
                ))->toBe([]);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }

            TestDatabase::dropAll($databases);
        }
    });
}

foreach ($plan->skip as $engine => $reason) {
    it("loads a SQLite dump on {$engine}")->skip($reason);
}
