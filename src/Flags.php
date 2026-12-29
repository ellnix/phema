<?php

declare(strict_types=1);

namespace Phema;

use Illuminate\Contracts\Config\Repository as Config;
use UnexpectedValueException;

/**
 * Reads an on/off setting. A config file may say "off" or "no", which PHP
 * would take for true.
 */
final readonly class Flags
{
    public function __construct(
        private Config $config,
    ) {}

    /**
     * @throws UnexpectedValueException for a value that means neither: guessing "on" would write files.
     */
    public function isOn(string $key): bool
    {
        return filter_var($this->config->get($key), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)
            ?? throw new UnexpectedValueException("The [{$key}] configuration value must be true or false.");
    }
}
