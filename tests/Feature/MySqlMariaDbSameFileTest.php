<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

/*
 * Section 4 of the design: developers on MySQL and on MariaDB who run the same
 * migrations get the same file.
 */
$plan = Engines::only('mysql', 'mariadb');

if ($plan->skip === [] && $plan->run === ['mysql', 'mariadb']) {
    it('writes the same file from MySQL and MariaDB', function (?string $mariaDriver) {
        $databases = [];
        $files = [];
        $path = sys_get_temp_dir().'/'.Engines::databaseName('a').'.same.php';

        try {
            config(['phema.schema_file' => $path, 'phema.dumps_enabled' => true]);

            foreach (['mysql' => 'a', 'mariadb' => 'b'] as $engine => $which) {
                $database = $databases[] = TestDatabase::fresh($engine, $which);

                if ($engine === 'mariadb' && $mariaDriver !== null) {
                    config(["database.connections.{$database->connection}.driver" => $mariaDriver]);
                    DB::purge($database->connection);
                }

                $schema = Schema::connection($database->connection);
                $schema->create('users', function (Blueprint $table): void {
                    $table->id();
                    $table->uuid('public_id')->unique();
                    $table->ulid('sort_id');
                    $table->string('email')->unique()->comment('it\'s the "login"');
                    $table->boolean('active')->default(true);
                    $table->tinyInteger('level')->default(3);
                    $table->enum('role', ['admin', 'member'])->default('member');
                    $table->set('flags', ['a', 'b'])->nullable();
                    $table->json('meta')->nullable();
                    $table->ipAddress('ip')->nullable();
                    $table->timestamps();
                    $table->dateTime('seen_at', 3)->useCurrent()->useCurrentOnUpdate();
                    $table->string('nickname')->nullable()->invisible();
                });
                $schema->create('posts', function (Blueprint $table): void {
                    $table->increments('id');
                    $table->foreignId('user_id')->constrained()->cascadeOnDelete()->cascadeOnUpdate();
                    $table->text('body');
                    $table->decimal('price', 12, 4)->default(0);
                    $table->float('score')->nullable();
                    $table->double('weight')->nullable();
                    $table->year('made')->default(2024);
                    $table->binary('digest', 32, true)->nullable();
                    $table->geometry('spot', 'point', 4326);
                    $table->geometry('shape', 'geometrycollection')->nullable();
                    $table->string('slug')->virtualAs("concat('p-', `user_id`, '')")->nullable();
                    $table->fullText('body');
                    $table->spatialIndex('spot');
                    $table->index(['made', 'price']);
                });
                $schema->create('notes', function (Blueprint $table): void {
                    $table->integer('id')->autoIncrement();
                    $table->string('title');
                    $table->comment('kept');
                    $table->engine('MyISAM');
                    $table->collation('utf8mb4_bin');
                });

                $schema->create('targets', function (Blueprint $table): void {
                    $table->id();
                    $table->integer('code')->nullable()->unique();
                });
                $schema->create('actions', function (Blueprint $table): void {
                    $table->id();
                    foreach (['plain', 'restricted', 'unchanged', 'cascaded', 'nulled'] as $column) {
                        $table->foreignId("{$column}_id")->nullable();
                    }
                    $table->integer('code');
                    $table->foreign('plain_id')->references('id')->on('targets');
                    $table->foreign('restricted_id')->references('id')->on('targets')->onDelete('restrict')->onUpdate('restrict');
                    $table->foreign('unchanged_id')->references('id')->on('targets')->onDelete('no action')->onUpdate('no action');
                    $table->foreign('cascaded_id')->references('id')->on('targets')->onDelete('cascade')->onUpdate('restrict');
                    $table->foreign('nulled_id')->references('id')->on('targets')->onDelete('set null')->onUpdate('cascade');
                    // MariaDB adds this one only with "no action" on delete.
                    $table->foreign('code')->references('code')->on('targets')->onDelete('no action')->onUpdate('cascade');
                });

                expect(Artisan::call('phema:dump', ['--database' => $database->connection]))->toBe(0);
                $files[] = (string) file_get_contents($path);
                unlink($path);
            }

            // The generated column is an expression, which the servers spell differently.
            $without = fn (string $file): string => (string) preg_replace('/^.*virtualAs.*\n/m', '', $file);

            $keys = fn (string $file): array => array_values(preg_grep('/->foreign\(/', explode("\n", $file)) ?: []);

            // Those of "actions" and the one of "posts".
            expect($keys($files[0]))->toHaveCount(7)
                ->and($keys($files[1]))->toBe($keys($files[0]));
            expect($without($files[1]))->toBe($without($files[0]));
        } finally {
            if (is_file($path)) {
                unlink($path);
            }

            TestDatabase::dropAll($databases);
        }
    })->with(['mariadb driver' => [null], 'mysql driver' => ['mysql']]);
} elseif ($plan->skip !== []) {
    it('writes the same file from MySQL and MariaDB')->skip('needs both MySQL and MariaDB');
}
