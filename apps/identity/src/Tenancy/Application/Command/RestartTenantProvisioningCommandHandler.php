<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\TenantProvisioning;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RestartTenantProvisioningCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private TenantProvisioning $provisioning,
        private ClockInterface $clock,
    ) {}

    public function __invoke(RestartTenantProvisioningCommand $command): void
    {
        $tenant = $this->tenants->findForUpdate($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        if ($command->takeOver && TenantStatus::Provisioning === $tenant->status()) {
            $tenant->takeOverProvisioning($this->clock->now());
        } else {
            $tenant->restartProvisioning($this->clock->now());
        }
        $this->provisioning->restart($tenant);
    }
}
