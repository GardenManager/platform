<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture\System;

use GardenManager\Platform\Persistence\System\SystemConnection;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/**
 * Stands in for an API Platform provider, which the tag makes one.
 */
final readonly class ProviderWithSystemLocator
{
    public function __construct(
        #[AutowireLocator([SystemConnection::class])]
        private ContainerInterface $locator,
    ) {}

    public function provide(): mixed
    {
        return $this->locator->get(SystemConnection::class);
    }
}
