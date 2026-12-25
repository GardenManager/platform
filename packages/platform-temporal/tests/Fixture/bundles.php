<?php

declare(strict_types=1);

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use GardenManager\Platform\Cqrs\PlatformCqrsBundle;
use GardenManager\Platform\Messaging\PlatformMessagingBundle;
use GardenManager\Platform\Observability\PlatformObservabilityBundle;
use GardenManager\Platform\Persistence\PlatformPersistenceBundle;
use GardenManager\Platform\Temporal\PlatformTemporalBundle;
use GardenManager\Platform\Tenancy\PlatformTenancyBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\MonologBundle\MonologBundle;

return [
    FrameworkBundle::class => ['all' => true],
    MonologBundle::class => ['all' => true],
    DoctrineBundle::class => ['all' => true],
    PlatformObservabilityBundle::class => ['all' => true],
    PlatformTenancyBundle::class => ['all' => true],
    PlatformPersistenceBundle::class => ['all' => true],
    PlatformCqrsBundle::class => ['all' => true],
    PlatformMessagingBundle::class => ['all' => true],
    PlatformTemporalBundle::class => ['all' => true],
];
