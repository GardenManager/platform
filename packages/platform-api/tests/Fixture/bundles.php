<?php

declare(strict_types=1);

use GardenManager\Platform\Api\PlatformApiBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;

return [
    FrameworkBundle::class => ['all' => true],
    PlatformApiBundle::class => ['all' => true],
];
