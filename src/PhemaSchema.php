<?php

declare(strict_types=1);

namespace Phema;

/**
 * The base class of a dumped schema file.
 */
abstract class PhemaSchema
{
    /**
     * Creates every table with Laravel's schema builder.
     */
    abstract public function definition(): void;

    /**
     * The migrations that the definition already contains.
     *
     * @return list<string>
     */
    abstract public function migrations(): array;
}
