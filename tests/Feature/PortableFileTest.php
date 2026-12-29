<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Phema\Load\Loader;
use Phema\PhemaSchema;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\TestDatabase;

$plan = Engines::only('sqlite', 'mysql', 'mariadb', 'pgsql');

foreach ($plan->run as $engine) {
    test("{$engine}: one schema file loads with the whole common structure", function () use ($engine) {
        $database = TestDatabase::fresh($engine);

        try {
            $schema = require __DIR__.'/../Fixtures/portable_schema.php';

            if (! $schema instanceof PhemaSchema) {
                throw new RuntimeException('The portable fixture must return a PhemaSchema.');
            }

            app(Loader::class)->load(DB::connection($database->connection), $schema);
            $builder = Schema::connection($database->connection);
            $columns = $builder->getColumns('portable_parents');
            $names = array_column($columns, 'name');

            expect($names)->toBe([
                'id', 'char_code', 'name', 'biography', 'tiny_summary', 'medium_summary', 'long_summary',
                'tiny_number', 'small_number', 'medium_number', 'number', 'big_number', 'unsigned_tiny',
                'unsigned_small', 'unsigned_medium', 'unsigned_number', 'unsigned_big', 'single_ratio', 'ratio', 'amount',
                'active', 'birth_date', 'local_date_time', 'zoned_date_time', 'local_time', 'zoned_time',
                'created_at', 'zoned_at', 'release_year', 'payload', 'fixed_payload', 'token', 'public_id', 'ip_address',
                'mac_address', 'settings', 'settings_b', 'status', 'commented', 'unqualified_ratio',
                'precise_date_time', 'precise_zoned_at', 'precise_time', 'length_payload', 'negative_number',
                'empty_string', 'enabled', 'quoted_string', 'question_string', 'namespace', 'greeting', 'quoted_status',
            ]);

            // Before MariaDB 10.7, uuid() creates a char(36).
            $nativeUuid = $engine === 'mariadb'
                && version_compare(DB::connection($database->connection)->getServerVersion(), '10.7', '>=');

            $types = match ($engine) {
                'mysql', 'mariadb' => [
                    'bigint', 'char', 'varchar', 'text', 'tinytext', 'mediumtext', 'longtext',
                    'tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'tinyint', 'smallint',
                    'mediumint', 'int', 'bigint', 'float', 'double', 'decimal', 'tinyint', 'date', 'datetime',
                    'datetime', 'time', 'time', 'timestamp', 'timestamp', 'year', 'blob', 'binary',
                    $nativeUuid ? 'uuid' : 'char', 'char', 'varchar', 'varchar',
                    $engine === 'mysql' ? 'json' : 'longtext', $engine === 'mysql' ? 'json' : 'longtext', 'enum', 'varchar',
                    'double', 'datetime', 'timestamp', 'time', 'varbinary', 'int', 'varchar', 'tinyint',
                    'varchar', 'varchar', 'varchar', 'varchar', 'enum',
                ],
                'pgsql' => [
                    'int8', 'bpchar', 'varchar', 'text', 'varchar', 'text', 'text', 'int2', 'int2',
                    'int4', 'int4', 'int8', 'int2', 'int2', 'int4', 'int4', 'int8', 'float4', 'float8',
                    'numeric', 'bool', 'date', 'timestamp', 'timestamptz', 'time', 'timetz',
                    'timestamp', 'timestamptz', 'int4', 'bytea', 'bytea', 'uuid', 'bpchar', 'inet',
                    'macaddr', 'json', 'jsonb', 'varchar', 'varchar', 'float8', 'timestamp', 'timestamptz',
                    'time', 'bytea', 'int4', 'varchar', 'bool', 'varchar', 'varchar', 'varchar', 'varchar', 'varchar',
                ],
                'sqlite' => [
                    'integer', 'varchar', 'varchar', 'text', 'text', 'text', 'text', 'integer',
                    'integer', 'integer', 'integer', 'integer', 'integer', 'integer', 'integer',
                    'integer', 'integer', 'float', 'double', 'numeric', 'tinyint', 'date', 'datetime',
                    'datetime', 'time', 'time', 'datetime', 'datetime', 'integer', 'blob', 'blob', 'varchar',
                    'varchar', 'varchar', 'varchar', 'text', 'text', 'varchar', 'varchar', 'float', 'datetime',
                    'datetime', 'time', 'blob', 'integer', 'varchar', 'tinyint', 'varchar', 'varchar', 'varchar',
                    'varchar', 'varchar',
                ],
                default => throw new RuntimeException("Unexpected engine [{$engine}]."),
            };

            $connection = DB::connection($database->connection);
            $actualTypes = in_array($engine, ['mysql', 'mariadb'], true)
                ? array_column($connection->select(
                    'select data_type as type_name from information_schema.columns where table_schema = database() '
                    .'and table_name = \'portable_parents\' order by ordinal_position'
                ), 'type_name')
                : array_column($columns, 'type_name');

            expect($actualTypes)->toBe($types);

            $indexes = collect($builder->getIndexes('portable_parents'));
            $primary = $indexes->firstWhere('primary', true);
            $unique = $indexes->firstWhere('name', 'portable_parents_name_unique');
            $plain = $indexes->firstWhere('name', 'portable_parents_status_year_index');

            if ($primary === null || $unique === null || $plain === null) {
                throw new RuntimeException('The portable parent indexes are missing.');
            }

            expect($primary['columns'])->toBe(['id'])
                ->and($unique['columns'])->toBe(['name'])
                ->and($unique['unique'])->toBeTrue()
                ->and($plain['columns'])->toBe(['status', 'release_year'])
                ->and($plain['unique'])->toBeFalse();

            $notePrimary = collect($builder->getIndexes('portable_notes'))->firstWhere('primary', true);

            if ($notePrimary === null) {
                throw new RuntimeException('The portable composite primary key is missing.');
            }

            expect($notePrimary['columns'])->toBe(['parent_id', 'position']);

            $foreign = $builder->getForeignKeys('portable_children');
            expect($foreign)->toHaveCount(1)
                ->and(data_get($foreign[0] ?? null, 'columns'))->toBe(['parent_id'])
                ->and(data_get($foreign[0] ?? null, 'foreign_table'))->toBe('portable_parents')
                ->and(data_get($foreign[0] ?? null, 'foreign_columns'))->toBe(['id'])
                ->and(data_get($foreign[0] ?? null, 'on_delete'))->toBe('cascade');

            foreach ([
                'portable_increment_ids', 'portable_integer_increment_ids', 'portable_tiny_increment_ids',
                'portable_small_increment_ids', 'portable_medium_increment_ids', 'portable_signed_ids',
            ] as $table) {
                $id = collect($builder->getColumns($table))->firstWhere('name', 'id');
                expect(data_get($id, 'auto_increment'))->toBeTrue();
            }

            $uuidPrimary = collect($builder->getIndexes('portable_uuid_keys'))->firstWhere('primary', true);
            expect(data_get($uuidPrimary, 'columns'))->toBe(['id']);

            $composite = $builder->getForeignKeys('portable_composite_children');
            expect(data_get($composite[0] ?? null, 'columns'))->toBe(['parent_id', 'part_id'])
                ->and(data_get($composite[0] ?? null, 'foreign_columns'))->toBe(['id', 'part_id']);

            $node = $builder->getForeignKeys('portable_nodes');
            expect(data_get($node[0] ?? null, 'foreign_table'))->toBe('portable_nodes')
                ->and(data_get($node[0] ?? null, 'on_delete'))->toBe('set null')
                ->and(data_get($node[0] ?? null, 'on_update'))->toBe('cascade');

            $restricted = $builder->getForeignKeys('portable_restricted_children');
            expect(data_get($restricted[0] ?? null, 'on_delete'))->toBe('restrict');

            $connection->table('portable_parents')->insert(['id' => 1]);
            $row = (array) $connection->table('portable_parents')->where('id', 1)->first();

            expect($row['char_code'])->toBe('AA')
                ->and($row['name'])->toBe('unknown')
                ->and($row['tiny_number'])->toEqual(1)
                ->and($row['small_number'])->toEqual(2)
                ->and($row['medium_number'])->toEqual(3)
                ->and($row['number'])->toEqual(4)
                ->and($row['big_number'])->toEqual(5)
                ->and($row['unsigned_tiny'])->toEqual(1)
                ->and($row['unsigned_small'])->toEqual(2)
                ->and($row['unsigned_medium'])->toEqual(3)
                ->and($row['unsigned_number'])->toEqual(4)
                ->and($row['unsigned_big'])->toEqual(5)
                ->and($row['single_ratio'])->toEqual(1.25)
                ->and($row['ratio'])->toEqual(1.5)
                ->and($row['amount'])->toEqual(12.34)
                ->and($row['active'])->toEqual(false)
                ->and($row['birth_date'])->toBe('2024-01-02')
                ->and($row['local_date_time'])->toBe('2024-01-02 03:04:05')
                ->and($row['zoned_date_time'])->toStartWith('2024-01-02 03:04:05')
                ->and($row['local_time'])->toBe('03:04:05')
                ->and($row['zoned_time'])->toStartWith('03:04:05')
                ->and($row['created_at'])->toBe('2024-01-02 03:04:05')
                ->and($row['zoned_at'])->toStartWith('2024-01-02 03:04:05')
                ->and($row['release_year'])->toEqual(2024)
                ->and($row['token'])->toBe('00000000-0000-0000-0000-000000000000')
                ->and($row['public_id'])->toBe('01ARZ3NDEKTSV4RRFFQ69G5FAV')
                ->and($row['ip_address'])->toBe('127.0.0.1')
                ->and($row['mac_address'])->toBe('00:00:00:00:00:00')
                ->and($row['status'])->toBe('draft')
                ->and($row['unqualified_ratio'])->toEqual(2.5)
                ->and($row['precise_date_time'])->toBe('2024-01-02 03:04:05.123')
                ->and($row['precise_zoned_at'])->toStartWith('2024-01-02 03:04:05.123456')
                ->and($row['precise_time'])->toBe('03:04:05.123')
                ->and($row['negative_number'])->toEqual(-7)
                ->and($row['empty_string'])->toBe('')
                ->and($row['enabled'])->toEqual(true)
                ->and($row['quoted_string'])->toBe("it's")
                ->and($row['question_string'])->toBe('what?')
                ->and($row['namespace'])->toBe('App\Models\User')
                ->and($row['greeting'])->toBe('héllo')
                ->and($row['quoted_status'])->toBe("it's");

            $connection->table('portable_children')->insert(['parent_id' => 1]);
            $connection->table('portable_notes')->insert(['parent_id' => 1, 'position' => 1]);
            $connection->table('portable_composite_parents')->insert(['id' => 1, 'part_id' => 2]);
            $connection->table('portable_composite_children')->insert(['parent_id' => 1, 'part_id' => 2]);
            $connection->table('portable_nodes')->insert(['id' => 1]);
            $connection->table('portable_nodes')->insert(['id' => 2, 'parent_id' => 1]);
            $connection->table('portable_restricted_children')->insert(['parent_id' => 1]);
            $connection->table('portable_uuid_keys')->insert(['id' => '00000000-0000-0000-0000-000000000000']);

            expect(fn () => $connection->table('portable_children')->insert(['parent_id' => 999]))
                ->toThrow(QueryException::class)
                ->and(fn () => $connection->table('portable_parents')->where('id', 1)->update(['status' => 'invalid']))
                ->toThrow(QueryException::class)
                ->and(fn () => $connection->table('portable_children')->insert(['parent_id' => 1, 'kind' => 'invalid']))
                ->toThrow(QueryException::class)
                ->and(fn () => $connection->table('portable_composite_children')->insert(['parent_id' => 1, 'part_id' => 999]))
                ->toThrow(QueryException::class)
                ->and(fn () => $connection->table('portable_parents')->where('id', 1)->delete())
                ->toThrow(QueryException::class);

            $migrations = $connection->table('migrations')->orderBy('batch')->get(['migration', 'batch'])
                ->map(fn (object $row): array => (array) $row)->all();
            expect($migrations)->toBe([
                ['migration' => '2024_01_01_000000_create_portable_parents_table', 'batch' => 1],
                ['migration' => '2024_01_01_000001_create_portable_children_table', 'batch' => 2],
                ['migration' => '2024_01_01_000002_create_portable_notes_table', 'batch' => 3],
                ['migration' => '2024_01_01_000003_create_remaining_portable_tables', 'batch' => 4],
            ]);
        } finally {
            TestDatabase::dropAll([$database]);
        }
    });
}

foreach ($plan->skip as $engine => $reason) {
    test("{$engine}: portable schema file")->skip($reason);
}
