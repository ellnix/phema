<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Dump\SchemaFile;
use Phema\Load\Loader;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

/*
 * Ordinary migrations on PostgreSQL, dumped, must load on every other engine.
 */
$source = Engines::only('pgsql');
$targets = Engines::only('sqlite', 'mysql', 'mariadb');

// An engine CI did not ask for registers nothing, since CI fails on a skip.
foreach ($source->skip + $targets->skip as $engine => $reason) {
    it("loads a PostgreSQL dump on {$engine}")->skip($reason);
}

foreach ($source->run === [] ? [] : $targets->run as $engine) {
    it("loads a PostgreSQL dump on {$engine}", function () use ($engine) {
        $databases = [];
        $path = sys_get_temp_dir().'/'.Engines::databaseName('a').'.portable.php';

        try {
            $from = $databases[] = TestDatabase::fresh('pgsql', 'a');
            $to = $databases[] = TestDatabase::fresh($engine, 'b');
            config(['phema.schema_file' => $path, 'phema.dumps_enabled' => true]);
            $schema = Schema::connection($from->connection);
            $schema->create('users', function (Blueprint $table): void {
                $table->id();
                $table->string('email')->unique();
                $table->string('name', 100)->default("O'Brien");
                $table->boolean('active')->default(true);
                $table->enum('role', ['admin', 'member'])->default('member');
                $table->uuid('public_id');
                $table->timestamps();
            });
            $schema->create('posts', function (Blueprint $table): void {
                $table->increments('id');
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->unsignedInteger('parent_id')->nullable();
                $table->string('title')->comment('shown in lists');
                $table->text('body')->nullable();
                $table->decimal('price', 12, 4)->default(0);
                $table->integer('views')->default(-1);
                $table->date('day')->nullable();
                $table->time('at')->nullable();
                $table->dateTime('published_at')->useCurrent();
                $table->double('score')->nullable();
                $table->json('meta')->nullable();
                $table->binary('raw')->nullable();
                $table->index(['title', 'day']);
                $table->foreign('parent_id')->references('id')->on('posts')->nullOnDelete();
            });
            $schema->create('post_user', function (Blueprint $table): void {
                $table->unsignedInteger('post_id');
                $table->foreignId('user_id');
                $table->primary(['post_id', 'user_id']);
                $table->foreign('post_id')->references('id')->on('posts');
                $table->foreign('user_id')->references('id')->on('users');
            });

            expect(Artisan::call('phema:dump', ['--database' => $from->connection]))->toBe(0);

            app(Loader::class)->load(DB::connection($to->connection), app(SchemaFile::class)->load());

            $loaded = Schema::connection($to->connection);

            foreach (['users', 'posts', 'post_user'] as $table) {
                expect($loaded->getColumnListing($table))->toBe($schema->getColumnListing($table));
            }

            expect($loaded->getForeignKeys('posts'))->toHaveCount(2)
                ->and($loaded->getForeignKeys('post_user'))->toHaveCount(2);

            // Both databases behave alike: keys count up, defaults apply, references and enums hold.
            foreach ([$from, $to] as $database) {
                $connection = DB::connection($database->connection);
                $public = '00000000-0000-0000-0000-000000000000';
                $user = $connection->table('users')->insertGetId(['email' => 'a@b.c', 'public_id' => $public]);
                $post = $connection->table('posts')->insertGetId(['user_id' => $user, 'title' => 't']);
                $row = (array) $connection->table('users')->join('posts', 'posts.user_id', '=', 'users.id')
                    ->first(['users.name', 'users.role', 'users.active', 'posts.price', 'posts.views']);

                expect([$user, $post, $row['name'], $row['role'], (bool) $row['active'], $row['price'], $row['views']])
                    ->toEqual([1, 1, "O'Brien", 'member', true, 0, -1])
                    ->and(fn () => $connection->table('post_user')->insert(['post_id' => 99, 'user_id' => $user]))
                    ->toThrow(QueryException::class)
                    ->and(fn () => $connection->table('users')->insert(['email' => 'x@y.z', 'public_id' => $public, 'role' => 'owner']))
                    ->toThrow(QueryException::class);
            }
        } finally {
            if (is_file($path)) {
                unlink($path);
            }

            TestDatabase::dropAll($databases);
        }
    });
}
