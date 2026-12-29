<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Phema\PhemaSchema;

return new class extends PhemaSchema
{
    public function definition(): void
    {
        Schema::create('portable_parents', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->char('char_code', 2)->default('AA');
            $table->string('name', 100)->default('unknown');
            $table->text('biography')->nullable();
            $table->tinyText('tiny_summary')->nullable();
            $table->mediumText('medium_summary')->nullable();
            $table->longText('long_summary')->nullable();
            $table->tinyInteger('tiny_number')->default(1);
            $table->smallInteger('small_number')->default(2);
            $table->mediumInteger('medium_number')->default(3);
            $table->integer('number')->default(4);
            $table->bigInteger('big_number')->default(5);
            $table->unsignedTinyInteger('unsigned_tiny')->default(1);
            $table->unsignedSmallInteger('unsigned_small')->default(2);
            $table->unsignedMediumInteger('unsigned_medium')->default(3);
            $table->unsignedInteger('unsigned_number')->default(4);
            $table->unsignedBigInteger('unsigned_big')->default(5);
            $table->float('single_ratio', 24)->default(1.25);
            $table->double('ratio')->default(1.5);
            $table->decimal('amount', 8, 2)->default('12.34');
            $table->boolean('active')->default(false);
            $table->date('birth_date')->default('2024-01-02');
            $table->dateTime('local_date_time', 0)->default('2024-01-02 03:04:05');
            $table->dateTimeTz('zoned_date_time', 0)->default('2024-01-02 03:04:05');
            $table->time('local_time', 0)->default('03:04:05');
            $table->timeTz('zoned_time', 0)->default('03:04:05');
            $table->timestamp('created_at', 0)->default('2024-01-02 03:04:05');
            $table->timestampTz('zoned_at', 0)->default('2024-01-02 03:04:05');
            $table->year('release_year')->default(2024);
            $table->binary('payload')->nullable();
            $table->binary('fixed_payload', 8, true)->nullable();
            $table->uuid('token')->default('00000000-0000-0000-0000-000000000000');
            $table->ulid('public_id')->default('01ARZ3NDEKTSV4RRFFQ69G5FAV');
            $table->ipAddress('ip_address')->default('127.0.0.1');
            $table->macAddress('mac_address')->default('00:00:00:00:00:00');
            $table->json('settings')->nullable();
            $table->jsonb('settings_b')->nullable();
            $table->enum('status', ['draft', 'published'])->default('draft');
            $table->string('commented', 100)->nullable()->comment('A portable comment');
            $table->float('unqualified_ratio')->default(2.5);
            $table->dateTime('precise_date_time', 3)->default('2024-01-02 03:04:05.123');
            $table->timestampTz('precise_zoned_at', 6)->default('2024-01-02 03:04:05.123456');
            $table->time('precise_time', 3)->default('03:04:05.123');
            $table->binary('length_payload', 8)->nullable();
            $table->integer('negative_number')->default(-7);
            $table->string('empty_string', 100)->default('');
            $table->boolean('enabled')->default(true);
            $table->string('quoted_string', 100)->default("it's");
            $table->string('question_string', 100)->default('what?');
            $table->string('namespace', 100)->default('App\Models\User');
            $table->string('greeting', 100)->default('héllo');
            $table->enum('quoted_status', ["it''s", 'other'])->default("it's");
            $table->unique(['name'], 'portable_parents_name_unique');
            $table->index(['status', 'release_year'], 'portable_parents_status_year_index');
            $table->comment('Portable parent rows');
        });

        Schema::create('portable_children', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('parent_id');
            $table->string('label', 100)->default('child');
            $table->enum('kind', ['regular', 'special'])->default('regular');
            $table->index(['parent_id'], 'portable_children_parent_id_index');
            $table->foreign(['parent_id'], 'portable_children_parent_id_foreign')
                ->references(['id'])->on('portable_parents')->onDelete('cascade');
        });

        Schema::create('portable_notes', function (Blueprint $table): void {
            $table->unsignedBigInteger('parent_id');
            $table->integer('position');
            $table->string('note', 100)->default('note');
            $table->primary(['parent_id', 'position']);
            $table->unique(['parent_id', 'note'], 'portable_notes_parent_id_note_unique');
            $table->foreign(['parent_id'], 'portable_notes_parent_id_foreign')
                ->references(['id'])->on('portable_parents')->onDelete('cascade');
        });

        Schema::create('portable_increment_ids', function (Blueprint $table): void {
            $table->increments('id');
        });
        Schema::create('portable_integer_increment_ids', function (Blueprint $table): void {
            $table->integerIncrements('id');
        });
        Schema::create('portable_tiny_increment_ids', function (Blueprint $table): void {
            $table->tinyIncrements('id');
        });
        Schema::create('portable_small_increment_ids', function (Blueprint $table): void {
            $table->smallIncrements('id');
        });
        Schema::create('portable_medium_increment_ids', function (Blueprint $table): void {
            $table->mediumIncrements('id');
        });
        Schema::create('portable_signed_ids', function (Blueprint $table): void {
            $table->bigInteger('id', true);
        });
        Schema::create('portable_uuid_keys', function (Blueprint $table): void {
            $table->uuid('id');
            $table->primary(['id']);
        });
        Schema::create('portable_composite_parents', function (Blueprint $table): void {
            $table->unsignedBigInteger('id');
            $table->unsignedBigInteger('part_id');
            $table->primary(['id', 'part_id']);
        });
        Schema::create('portable_composite_children', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('parent_id');
            $table->unsignedBigInteger('part_id');
            $table->foreign(['parent_id', 'part_id'], 'portable_composite_children_foreign')
                ->references(['id', 'part_id'])->on('portable_composite_parents')->onDelete('cascade');
        });
        Schema::create('portable_nodes', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->foreign(['parent_id'], 'portable_nodes_parent_id_foreign')
                ->references(['id'])->on('portable_nodes')->onDelete('set null')->onUpdate('cascade');
        });
        Schema::create('portable_restricted_children', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('parent_id');
            $table->foreign(['parent_id'], 'portable_restricted_children_parent_id_foreign')
                ->references(['id'])->on('portable_parents')->onDelete('restrict');
        });
    }

    public function migrations(): array
    {
        return [
            '2024_01_01_000000_create_portable_parents_table',
            '2024_01_01_000001_create_portable_children_table',
            '2024_01_01_000002_create_portable_notes_table',
            '2024_01_01_000003_create_remaining_portable_tables',
        ];
    }
};
