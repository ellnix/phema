<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Illuminate\Config\Repository;
use RuntimeException;

/**
 * A configuration whose connections cannot be read, while it is told to be broken.
 */
final class BreakableConfig extends Repository
{
    public bool $broken = false;

    /**
     * @param  array<mixed>|string  $key
     */
    public function get($key, $default = null)
    {
        if ($this->broken && is_string($key) && str_starts_with($key, 'database.connections.')) {
            throw new RuntimeException('broken config');
        }

        return parent::get($key, $default);
    }
}
