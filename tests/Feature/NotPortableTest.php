<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\FakeSchema;
use Phema\Tests\Support\TestDatabase;

foreach (Engines::only('sqlite', 'pgsql')->run as $engine) {
    test("{$engine}: an index name shared by two tables fails loudly", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $schema = new FakeSchema(function (): void {
                foreach (['first', 'second'] as $name) {
                    Schema::create($name, function (Blueprint $table): void {
                        $table->bigIncrements('id');
                        $table->string('value');
                        $table->index(['value'], 'shared_index');
                    });
                }
            });

            expect(fn () => app(Loader::class)->load(DB::connection($database->connection), $schema))
                ->toThrow(LoadFailed::class);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('mysql', 'sqlsrv')->run as $engine) {
    test("{$engine}: an index on text fails loudly", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $schema = new FakeSchema(function (): void {
                Schema::create('documents', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->text('body');
                    $table->index(['body'], 'documents_body_index');
                });
            });

            expect(fn () => app(Loader::class)->load(DB::connection($database->connection), $schema))
                ->toThrow(LoadFailed::class);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });

}

foreach (Engines::only('mysql', 'mariadb')->run as $engine) {
    test("{$engine}: a composite index over 3072 bytes fails loudly", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $schema = new FakeSchema(function (): void {
                Schema::create('wide_rows', function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->string('first', 1000);
                    $table->string('second', 1000);
                    $table->index(['first', 'second'], 'wide_rows_first_second_index');
                });
            });

            expect(fn () => app(Loader::class)->load(DB::connection($database->connection), $schema))
                ->toThrow(LoadFailed::class);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach (Engines::only('sqlite', 'pgsql', 'mysql', 'mariadb', 'sqlsrv')->skip as $engine => $reason) {
    test("{$engine}: portability limits")->skip($reason);
}
