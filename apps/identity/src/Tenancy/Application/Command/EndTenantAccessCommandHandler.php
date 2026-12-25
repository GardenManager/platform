<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Application\TenantInRun;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantNotInRun;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class EndTenantAccessCommandHandler
{
    public function __construct(
        private TenantInRun $tenants,
        private TenancyAccess $access,
    ) {}

    /**
     * @throws TenantNotInRun
     */
    public function __invoke(EndTenantAccessCommand $command): void
    {
        $this->access->removeTenantNow($this->tenants->lock($command->tenantId, $command->run, TenantStatus::Deleting));
    }
}
