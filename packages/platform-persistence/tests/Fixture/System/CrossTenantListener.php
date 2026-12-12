<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture\System;

use GardenManager\Platform\Persistence\System\SystemConnection;
use Symfony\Component\Console\Event\ConsoleCommandEvent;

/**
 * A cross-tenant job that a console event starts.
 */
final readonly class CrossTenantListener
{
    public function __construct(
        private SystemConnection $connection,
    ) {}

    public function __invoke(ConsoleCommandEvent $event): void
    {
        $this->connection->fetchOne('SELECT 1');
    }
}
