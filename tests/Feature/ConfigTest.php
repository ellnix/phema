<?php

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use Phema\PhemaServiceProvider;
use Phema\Tests\Support\ConfigFile;

test('merges the config defaults into the application', function () {
    $config = (array) config('phema');

    expect(array_keys($config))->toBe([
        'dumps_enabled',
        'auto_dump_on_migration',
        'schema_file',
        'ignore',
    ])
        ->and($config['dumps_enabled'])->toBeTrue()
        ->and($config['auto_dump_on_migration'])->toBeFalse()
        ->and($config['schema_file'])->toBe(database_path('schema.php'))
        ->and($config['ignore'])->toBe([]);
});

test('publishes the config under the phema-config tag', function () {
    $paths = ServiceProvider::pathsToPublish(PhemaServiceProvider::class, 'phema-config');

    expect($paths)->toHaveCount(1);

    foreach ($paths as $source => $destination) {
        expect(realpath((string) $source))->toBe(realpath(__DIR__.'/../../config/phema.php'))
            ->and($destination)->toBe(config_path('phema.php'));
    }
});

test('dumps_enabled can be overridden by its environment variable', function () {
    expect(ConfigFile::load(['PHEMA_DUMPS_ENABLED' => 'false'])['dumps_enabled'])->toBeFalse()
        ->and(ConfigFile::load(['PHEMA_DUMPS_ENABLED' => 'true'])['dumps_enabled'])->toBeTrue();
});

test('schema_file can be overridden by its environment variable', function () {
    expect(ConfigFile::load(['PHEMA_SCHEMA_FILE' => 'custom/schema.php'])['schema_file'])
        ->toBe('custom/schema.php');
});

test('auto dump is on only in the local environment by default', function () {
    foreach (['local' => true, 'testing' => false, 'production' => false, 'staging' => false] as $environment => $expected) {
        $config = ConfigFile::load([
            'APP_ENV' => $environment,
            'PHEMA_AUTO_DUMP_ON_MIGRATION' => null,
        ]);

        expect($config['auto_dump_on_migration'])->toBe($expected);
    }
});

test('auto dump is off when APP_ENV is unset', function () {
    expect(ConfigFile::load([
        'APP_ENV' => null,
        'PHEMA_AUTO_DUMP_ON_MIGRATION' => null,
    ])['auto_dump_on_migration'])->toBeFalse();
});

test('the auto dump environment variable overrides the local default', function () {
    expect(ConfigFile::load([
        'APP_ENV' => 'local',
        'PHEMA_AUTO_DUMP_ON_MIGRATION' => 'false',
    ])['auto_dump_on_migration'])->toBeFalse()
        ->and(ConfigFile::load([
            'APP_ENV' => 'production',
            'PHEMA_AUTO_DUMP_ON_MIGRATION' => 'true',
        ])['auto_dump_on_migration'])->toBeTrue();
});

test('ignore has no environment variable', function () {
    expect(ConfigFile::load(['PHEMA_IGNORE' => 'table:posts'])['ignore'])->toBe([]);
});
