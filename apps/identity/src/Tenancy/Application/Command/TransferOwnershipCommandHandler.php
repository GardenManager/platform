<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\OwnershipChange;
use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Identity\Tenancy\Domain\Exception\AlreadyOwner;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantOwnerNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Identity\Tenancy\Domain\Policy\OwnershipPolicy;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class TransferOwnershipCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private OwnershipPolicy $ownership,
        private MembershipRepository $memberships,
        private OwnershipChange $change,
    ) {}

    /**
     * The lock of the tenant lets its owners change one command at a time. The number of owners stays, so the last owner
     * may hand over and a tenant with the most owners too.
     */
    public function __invoke(TransferOwnershipCommand $command): void
    {
        $tenant = $this->tenants->findForUpdate($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        $this->ownership->lockForChange(PersonalPrincipal::idOf($command->principal), $tenant);
        $from = $this->memberships->ofUserForUpdate($command->tenantId, $command->fromUserId) ?? throw MembershipNotFound::ofUser($command->tenantId, $command->fromUserId);
        if (MembershipRole::Owner !== $from->role()) {
            throw TenantOwnerNotFound::of($command->tenantId, $command->fromUserId);
        }
        $to = $this->memberships->ofUserForUpdate($command->tenantId, $command->toUserId) ?? throw MembershipNotFound::ofUser($command->tenantId, $command->toUserId);
        if (MembershipRole::Owner === $to->role()) {
            throw AlreadyOwner::of($command->tenantId, $command->toUserId);
        }
        $this->change->promote($to);
        $this->change->demote($from);
    }
}
