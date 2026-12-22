<?php

declare(strict_types=1);

use GardenManager\Notification\Kernel;

require_once dirname(__DIR__) . '/vendor/autoload_runtime.php';

return static function (array $context): Kernel {
    $environment = $context['APP_ENV'] ?? null;
    if (!is_string($environment)) {
        throw new LogicException('APP_ENV is not set.');
    }

    return new Kernel($environment, (bool) ($context['APP_DEBUG'] ?? false));
};
