<?php

declare(strict_types=1);

use GardenManager\Platform\Authz\PlatformAuthzBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;

return [
    FrameworkBundle::class => ['all' => true],
    PlatformAuthzBundle::class => ['all' => true],
];
