<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture\System;

use GardenManager\Platform\Persistence\System\SystemConnection;
use Psr\Container\ContainerInterface;
use Symfony\Contracts\Service\ServiceSubscriberInterface;

/**
 * Stands in for an API Platform processor, which the tag makes one.
 */
final readonly class ProcessorSubscribingToSystemConnection implements ServiceSubscriberInterface
{
    public function __construct(
        private ContainerInterface $locator,
    ) {}

    public static function getSubscribedServices(): array
    {
        return [SystemConnection::class];
    }

    public function process(): mixed
    {
        return $this->locator->get(SystemConnection::class);
    }
}
