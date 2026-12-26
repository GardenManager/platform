<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\TenantData;
use GardenManager\Identity\Tenancy\Application\TenantInRun;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantNotInRun;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RemoveTenantDataCommandHandler
{
    public function __construct(
        private TenantInRun $tenants,
        private TenantData $data,
    ) {}

    /**
     * @throws TenantNotInRun
     */
    public function __invoke(RemoveTenantDataCommand $command): void
    {
        $tenant = $this->tenants->lock($command->tenantId, $command->run, TenantStatus::Deleting);
        $tenant->commitDeletion();
        $this->data->remove($tenant, RemoveTenantDataCommand::BATCH);
    }
}
