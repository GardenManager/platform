<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\DefaultRoles;
use GardenManager\Identity\Tenancy\Application\ProvisionedTenant;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RemoveDefaultRolesCommandHandler
{
    public function __construct(
        private ProvisionedTenant $tenants,
        private DefaultRoles $defaultRoles,
    ) {}

    public function __invoke(RemoveDefaultRolesCommand $command): void
    {
        $tenant = $this->tenants->find($command->tenantId, $command->run);
        if (null !== $tenant) {
            $this->defaultRoles->removeFrom($tenant, $command->principal);
        }
    }
}
