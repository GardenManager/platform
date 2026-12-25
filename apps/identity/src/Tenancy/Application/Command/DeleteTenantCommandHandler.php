<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Application\TenantDeletionRequest;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantNameNotConfirmed;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class DeleteTenantCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private TenantDeletionRequest $deletion,
    ) {}

    /**
     * @throws TenantNotFound also for a tenant of another organization
     * @throws TenantNameNotConfirmed
     */
    public function __invoke(DeleteTenantCommand $command): void
    {
        $userId = PersonalPrincipal::idOf($command->principal);
        $tenant = $this->tenants->findForUpdate($command->tenantId);
        if (null === $tenant || !$tenant->organizationId()->equals($command->organizationId)) {
            throw TenantNotFound::tenant($command->tenantId);
        }
        $this->deletion->start($tenant, $command->name, $userId);
    }
}
