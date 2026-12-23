<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\OwnershipChange;
use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantOwnersFull;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Identity\Tenancy\Domain\Policy\OwnershipPolicy;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class PromoteMemberCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private OwnershipPolicy $ownership,
        private MembershipRepository $memberships,
        private OwnershipChange $change,
    ) {}

    /**
     * The lock of the tenant lets its owners change one command at a time, so that two promotions do not pass the limit.
     */
    public function __invoke(PromoteMemberCommand $command): void
    {
        $tenant = $this->tenants->findForUpdate($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        $owners = $this->ownership->lockForChange(PersonalPrincipal::idOf($command->principal), $tenant);
        $membership = $this->memberships->ofUserForUpdate($command->tenantId, $command->userId) ?? throw MembershipNotFound::ofUser($command->tenantId, $command->userId);
        if (MembershipRole::Owner !== $membership->role() && count($owners) >= Membership::MAX_OWNERS) {
            throw TenantOwnersFull::of($command->tenantId);
        }
        $this->change->promote($membership);
    }
}
