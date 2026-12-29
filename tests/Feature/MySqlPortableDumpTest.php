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
 * Ordinary migrations run on MySQL or MariaDB, dumped, must load on every other engine.
 */
function runPortableMigrations(string $connection): void
{
    $schema = Schema::connection($connection);
    $schema->create('users', function (Blueprint $table): void {
        $table->id();
        $table->uuid('public_id')->unique();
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
        $table->string('title')->comment('shown in lists');
        $table->text('body')->nullable();
        $table->json('meta')->nullable();
        $table->decimal('price', 12, 4)->default(0);
        $table->date('day')->nullable();
        $table->time('at')->nullable();
        $table->dateTime('published_at')->useCurrent();
        $table->float('score')->nullable();
        $table->binary('raw')->nullable();
        $table->index(['title', 'day']);
        $table->foreign('parent_id')->references('id')->on('posts')->nullOnDelete();
    });
    $schema->create('post_user', function (Blueprint $table): void {
        $table->foreignId('post_id')->constrained();
        $table->foreignId('user_id')->constrained();
        $table->primary(['post_id', 'user_id']);
    });
}

$plan = Engines::only('mysql', 'mariadb');

foreach ($plan->run as $source) {
    foreach (array_diff(Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql')->run, [$source]) as $target) {
        it("loads a {$source} dump on {$target}", function () use ($source, $target) {
            $databases = [];
            $path = sys_get_temp_dir().'/'.Engines::databaseName('a').'.portable.php';

            try {
                $a = $databases[] = TestDatabase::fresh($source, 'a');
                $b = $databases[] = TestDatabase::fresh($target, 'b');
                config(['phema.schema_file' => $path, 'phema.dumps_enabled' => true]);
                runPortableMigrations($a->connection);

                expect(Artisan::call('phema:dump', ['--database' => $a->connection]))->toBe(0);

                app(Loader::class)->load(DB::connection($b->connection), app(SchemaFile::class)->load());

                $from = Schema::connection($a->connection);
                $to = Schema::connection($b->connection);

                foreach (['users', 'posts', 'post_user'] as $table) {
                    expect($to->getColumnListing($table))->toBe($from->getColumnListing($table));
                }

                expect($to->getForeignKeys('posts'))->toHaveCount(2)
                    ->and($to->getForeignKeys('post_user'))->toHaveCount(2);

                DB::connection($b->connection)->table('users')->insert(['public_id' => '0b0f7a1e-2c8a-4f7e-9d55-0a6f3f0f2b11', 'email' => 'a@example.com']);
                expect(DB::connection($b->connection)->table('users')->value('name'))->toBe("O'Brien");
            } finally {
                if (is_file($path)) {
                    unlink($path);
                }

                TestDatabase::dropAll($databases);
            }
        });
    }
}

foreach ($plan->skip as $source => $reason) {
    it("loads a {$source} dump elsewhere")->skip($reason);
}
