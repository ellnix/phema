<?php

declare(strict_types=1);

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Phema\Load\Loader;
use Phema\PhemaSchema;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\MySql;

foreach (MySql::variants() as $variant) {
    test("{$variant}: a not null timestamp gains no default, and the setting comes back", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            // The default of MariaDB 10.6.
            $a->statement('set session explicit_defaults_for_timestamp = 0');
            config(['database.default' => $a->getName()]);

            app(Loader::class)->load($a, new class extends PhemaSchema
            {
                public function definition(): void
                {
                    Schema::create('events', function (Blueprint $table) {
                        $table->timestamp('happened_at', 0);
                    });
                }

                public function migrations(): array
                {
                    return [];
                }
            });

            expect(MySql::snapshotOfTable($a, 'events'))->not->toContain('DEFAULT', 'ON UPDATE')
                ->and($a->scalar('select @@session.explicit_defaults_for_timestamp'))->toBeIn([0, '0']);
        });
    });
}

foreach (Engines::only('mysql', 'mariadb')->skip as $engine => $reason) {
    test("{$engine}: load timestamp test")->skip($reason);
}
