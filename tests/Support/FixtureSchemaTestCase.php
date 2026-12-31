<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Foundation\Application;
use Phema\Tests\TestCase;

/**
 * An application whose schema file is the fixture, on SQLite in memory.
 */
abstract class FixtureSchemaTestCase extends TestCase
{
    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'prepared');
        $app['config']->set('database.connections.prepared', Engines::connectionConfig('sqlite', ':memory:'));
        $app['config']->set('phema.schema_file', __DIR__.'/../Fixtures/load_schema.php');
    }
}
