<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Phema\PhemaSchema;

return new class extends PhemaSchema
{
    public function definition(): void
    {
        Schema::create('load_parents', function (Blueprint $table): void {
            $table->bigIncrements('id');
        });

        Schema::create('load_children', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('parent_id');
            $table->foreign(['parent_id'], 'load_children_parent_id_foreign')
                ->references(['id'])->on('load_parents');
        });
    }

    public function migrations(): array
    {
        return [
            '2024_01_01_000001_m1',
            '2024_01_01_000002_m2',
            '2024_01_01_000002_m2',
        ];
    }
};
