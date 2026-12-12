<?php

declare(strict_types=1);

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use GardenManager\Platform\Persistence\PlatformPersistenceBundle;
use GardenManager\Platform\Tenancy\PlatformTenancyBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;

return [
    FrameworkBundle::class => ['all' => true],
    DoctrineBundle::class => ['all' => true],
    PlatformTenancyBundle::class => ['all' => true],
    PlatformPersistenceBundle::class => ['all' => true],
];
