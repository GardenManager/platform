<?php

declare(strict_types=1);

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use GardenManager\Platform\Api\PlatformApiBundle;
use GardenManager\Platform\Cqrs\PlatformCqrsBundle;
use GardenManager\Platform\Messaging\PlatformMessagingBundle;
use GardenManager\Platform\Observability\PlatformObservabilityBundle;
use GardenManager\Platform\Persistence\PlatformPersistenceBundle;
use GardenManager\Platform\Tenancy\PlatformTenancyBundle;
use GardenManager\Platform\Translation\PlatformTranslationBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;

return [
    FrameworkBundle::class => ['all' => true],
    MonologBundle::class => ['all' => true],
    TwigBundle::class => ['all' => true],
    DoctrineBundle::class => ['all' => true],
    DoctrineMigrationsBundle::class => ['all' => true],
    PlatformApiBundle::class => ['all' => true],
    PlatformCqrsBundle::class => ['all' => true],
    PlatformObservabilityBundle::class => ['all' => true],
    PlatformTenancyBundle::class => ['all' => true],
    PlatformPersistenceBundle::class => ['all' => true],
    PlatformMessagingBundle::class => ['all' => true],
    PlatformTranslationBundle::class => ['dev' => true, 'test' => true],
];
