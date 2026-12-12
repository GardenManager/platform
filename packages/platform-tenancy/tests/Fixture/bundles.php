<?php

declare(strict_types=1);

use GardenManager\Platform\Tenancy\PlatformTenancyBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;

return [
    FrameworkBundle::class => ['all' => true],
    PlatformTenancyBundle::class => ['all' => true],
];
