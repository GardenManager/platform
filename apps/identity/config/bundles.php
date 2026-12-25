<?php

declare(strict_types=1);

use ApiPlatform\Symfony\Bundle\ApiPlatformBundle;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use GardenManager\Platform\Api\PlatformApiBundle;
use GardenManager\Platform\Audit\PlatformAuditBundle;
use GardenManager\Platform\Authz\PlatformAuthzBundle;
use GardenManager\Platform\Cqrs\PlatformCqrsBundle;
use GardenManager\Platform\Messaging\PlatformMessagingBundle;
use GardenManager\Platform\Observability\PlatformObservabilityBundle;
use GardenManager\Platform\Persistence\PlatformPersistenceBundle;
use GardenManager\Platform\RateLimit\PlatformRateLimitBundle;
use GardenManager\Platform\Security\PlatformSecurityBundle;
use GardenManager\Platform\Temporal\PlatformTemporalBundle;
use GardenManager\Platform\Tenancy\PlatformTenancyBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Vanta\Integration\Symfony\Temporal\TemporalBundle;

return [
    FrameworkBundle::class => ['all' => true],
    MonologBundle::class => ['all' => true],
    SecurityBundle::class => ['all' => true],
    DoctrineBundle::class => ['all' => true],
    DoctrineMigrationsBundle::class => ['all' => true],
    ApiPlatformBundle::class => ['all' => true],
    PlatformApiBundle::class => ['all' => true],
    PlatformCqrsBundle::class => ['all' => true],
    PlatformObservabilityBundle::class => ['all' => true],
    PlatformSecurityBundle::class => ['all' => true],
    PlatformRateLimitBundle::class => ['all' => true],
    PlatformTenancyBundle::class => ['all' => true],
    PlatformPersistenceBundle::class => ['all' => true],
    PlatformMessagingBundle::class => ['all' => true],
    PlatformAuditBundle::class => ['all' => true],
    PlatformAuthzBundle::class => ['all' => true],
    PlatformTemporalBundle::class => ['all' => true],
    TemporalBundle::class => ['all' => true],
];
