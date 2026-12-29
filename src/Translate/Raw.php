<?php

declare(strict_types=1);

namespace Phema\Translate;

/**
 * SQL that is printed as DB::raw(). Only valid as the argument of default(),
 * because the file holds no other raw SQL.
 */
final readonly class Raw
{
    public function __construct(
        public string $sql,
    ) {}
}
