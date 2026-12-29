<?php

declare(strict_types=1);

use Illuminate\Database\MySqlConnection;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\MySql;
use Phema\Tests\Support\MySqlSnapshot;
use Phema\Tests\Support\RoundTrip;

/*
 * Round trips that need a setting of the connection: the MariaDB fixtures
 * through the mysql driver, and a table prefix.
 */
foreach (Engines::only('mariadb')->run as $engine) {
    foreach (glob(dirname(__DIR__).'/Fixtures/mariadb/*.sql') ?: [] as $fixture) {
        it('round-trips mariadb/'.basename($fixture).' through the mysql driver', function () use ($engine, $fixture) {
            $result = RoundTrip::of($engine, (string) file_get_contents($fixture), ['driver' => 'mysql']);

            expect($result['snapshots'][1])->toBe($result['snapshots'][0])
                ->and($result['files'][1])->toBe($result['files'][0]);
        });
    }
}

foreach (MySql::variants() as $variant) {
    test("{$variant}: round-trips prefixed tables and leaves the others alone", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $a->statement('create table pre_users (id bigint unsigned auto_increment primary key, email varchar(100), unique key pre_users_email_unique (email))');
            $a->statement('create table pre_posts (id int primary key, user_id bigint unsigned, key by_user (user_id), constraint owner foreign key (user_id) references pre_users (id))');
            $a->statement('create table other (id int primary key)');

            $loaded = MySql::onPrefix($b, 'pre_');
            [$first, $second] = MySql::roundTrip(MySql::onPrefix($a, 'pre_'), $loaded);

            $expected = MySqlSnapshot::expected(MySqlSnapshot::of($a), $a->isMaria());
            unset($expected['table other']);

            expect(MySqlSnapshot::of($loaded))->toBe($expected)
                ->and($second)->toBe($first)
                ->and($first)->not->toContain('pre_posts', "'other'");
        });
    });
}

foreach (Engines::only('mysql', 'mariadb')->skip as $engine => $reason) {
    test("{$engine}: round trips with settings")->skip($reason);
}
