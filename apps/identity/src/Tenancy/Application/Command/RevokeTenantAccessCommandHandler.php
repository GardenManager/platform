<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\ProvisionedTenant;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RevokeTenantAccessCommandHandler
{
    public function __construct(
        private ProvisionedTenant $tenants,
        private TenancyAccess $access,
    ) {}

    public function __invoke(RevokeTenantAccessCommand $command): void
    {
        $tenant = $this->tenants->find($command->tenantId, $command->run);
        if (null !== $tenant) {
            $this->access->removeTenantNow($tenant);
        }
    }
}
