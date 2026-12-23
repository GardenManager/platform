<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\MembershipRemoval;
use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Identity\Tenancy\Domain\Policy\OwnershipPolicy;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RemoveMemberCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private OwnershipPolicy $ownership,
        private MembershipRemoval $removal,
    ) {}

    /**
     * The tenant is locked first, so that a change of its owners that runs meanwhile shows in all that follows.
     */
    public function __invoke(RemoveMemberCommand $command): void
    {
        $tenant = $this->tenants->findForShare($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        $this->ownership->assertMayRemove(PersonalPrincipal::idOf($command->principal), $tenant, $command->userId);
        $this->removal->remove($command->principal, $command->tenantId, $command->userId);
    }
}
