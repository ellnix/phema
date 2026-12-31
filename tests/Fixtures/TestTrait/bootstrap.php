<?php

declare(strict_types=1);

use Illuminate\Testing\ParallelRunner;

use function Orchestra\Testbench\container;

require __DIR__.'/../../../vendor/autoload.php';

// A package has no bootstrap/app.php for Laravel's parallel runner to start.
ParallelRunner::resolveApplicationUsing(fn () => container()->createApplication());
