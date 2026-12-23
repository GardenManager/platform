<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\OwnershipChange;
use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantOwnerNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Identity\Tenancy\Domain\Policy\LastOwnerPolicy;
use GardenManager\Identity\Tenancy\Domain\Policy\OwnershipPolicy;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class DemoteOwnerCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private OwnershipPolicy $ownership,
        private LastOwnerPolicy $lastOwner,
        private OwnershipChange $change,
    ) {}

    /**
     * The lock of the tenant lets its owners change one command at a time.
     */
    public function __invoke(DemoteOwnerCommand $command): void
    {
        $tenant = $this->tenants->findForUpdate($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        $this->ownership->lockForChange(PersonalPrincipal::idOf($command->principal), $tenant);
        $membership = $this->lastOwner->lockForRemovalOrDemotion($command->tenantId, $command->userId);
        if (MembershipRole::Owner !== $membership->role()) {
            throw TenantOwnerNotFound::of($command->tenantId, $command->userId);
        }
        $this->change->demote($membership);
    }
}
