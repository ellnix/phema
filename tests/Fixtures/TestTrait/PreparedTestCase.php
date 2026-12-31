<?php

declare(strict_types=1);

namespace Phema\Tests\Fixtures\TestTrait;

use Illuminate\Database\Events\DatabaseRefreshed;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Phema\Tests\Support\Engines;
use Phema\Tests\TestCase;

/**
 * The base of the test cases that the trait is run with, each in a test run of
 * its own, configured through the environment. Every preparation is written to
 * a log with the database it was for.
 */
abstract class PreparedTestCase extends TestCase
{
    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $engine = (string) getenv('PHEMA_TRAIT_ENGINE');

        $app['config']->set('database.default', 'prepared');
        $app['config']->set('database.connections.prepared', Engines::connectionConfig($engine, (string) getenv('PHEMA_TRAIT_DATABASE')));
        $app['config']->set('phema.schema_file', (string) getenv('PHEMA_TRAIT_SCHEMA'));
        $app->useDatabasePath((string) getenv('PHEMA_TRAIT_PATH'));

        match (getenv('PHEMA_TRAIT_GUARD')) {
            'production' => $app->detectEnvironment(fn (): string => 'production'),
            'prohibited' => DB::prohibitDestructiveCommands(),
            default => null,
        };

        $app['events']->listen(DatabaseRefreshed::class, static function () use ($app): void {
            file_put_contents(
                (string) getenv('PHEMA_TRAIT_LOG'),
                $app['db']->connection()->getDatabaseName()."\n",
                FILE_APPEND,
            );
        });
    }
}
