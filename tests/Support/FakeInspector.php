<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Database\Connection;
use Phema\Read\Inspector;

/**
 * An inspector that finds nothing.
 */
final class FakeInspector implements Inspector
{
    public function indexes(Connection $connection): array
    {
        return [];
    }

    public function columnFacts(Connection $connection): array
    {
        return [];
    }

    public function foreignKeyFacts(Connection $connection): array
    {
        return [];
    }

    public function tableFacts(Connection $connection): array
    {
        return [];
    }

    public function extensionTables(Connection $connection): array
    {
        return [];
    }

    public function problems(Connection $connection): array
    {
        return [];
    }
}
