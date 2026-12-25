<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\ProvisionedTenant;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class GrantTenantAccessCommandHandler
{
    public function __construct(
        private ProvisionedTenant $tenants,
        private TenancyAccess $access,
    ) {}

    public function __invoke(GrantTenantAccessCommand $command): void
    {
        $this->access->provisionTenant($this->tenants->lock($command->tenantId, $command->run));
    }
}
