<?php

declare(strict_types=1);

use GardenManager\Platform\Observability\PlatformObservabilityBundle;
use GardenManager\Platform\RateLimit\PlatformRateLimitBundle;
use GardenManager\Platform\Tenancy\PlatformTenancyBundle;
use GardenManager\Platform\Translation\PlatformTranslationBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\UX\Icons\UXIconsBundle;
use Symfony\UX\LiveComponent\LiveComponentBundle;
use Symfony\UX\StimulusBundle\StimulusBundle;
use Symfony\UX\Toolkit\UXToolkitBundle;
use Symfony\UX\Turbo\TurboBundle;
use Symfony\UX\TwigComponent\TwigComponentBundle;
use Symfonycasts\TailwindBundle\SymfonycastsTailwindBundle;
use TalesFromADev\Twig\Extra\Tailwind\Bridge\Symfony\Bundle\TalesFromADevTwigExtraTailwindBundle;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

return [
    FrameworkBundle::class => ['all' => true],
    MonologBundle::class => ['all' => true],
    SecurityBundle::class => ['all' => true],
    TwigBundle::class => ['all' => true],
    TwigExtraBundle::class => ['all' => true],
    TwigComponentBundle::class => ['all' => true],
    LiveComponentBundle::class => ['all' => true],
    UXIconsBundle::class => ['all' => true],
    TalesFromADevTwigExtraTailwindBundle::class => ['all' => true],
    StimulusBundle::class => ['all' => true],
    TurboBundle::class => ['all' => true],
    SymfonycastsTailwindBundle::class => ['all' => true],
    UXToolkitBundle::class => ['dev' => true],
    PlatformObservabilityBundle::class => ['all' => true],
    PlatformRateLimitBundle::class => ['all' => true],
    PlatformTenancyBundle::class => ['all' => true],
    PlatformTranslationBundle::class => ['dev' => true, 'test' => true],
];
