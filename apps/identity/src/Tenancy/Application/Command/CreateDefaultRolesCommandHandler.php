<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\DefaultRoles;
use GardenManager\Identity\Tenancy\Application\ProvisionedTenant;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateDefaultRolesCommandHandler
{
    public function __construct(
        private ProvisionedTenant $tenants,
        private DefaultRoles $defaultRoles,
        private ClockInterface $clock,
    ) {}

    public function __invoke(CreateDefaultRolesCommand $command): void
    {
        $this->defaultRoles->createIn($this->tenants->lock($command->tenantId, $command->run), $this->clock->now());
    }
}
