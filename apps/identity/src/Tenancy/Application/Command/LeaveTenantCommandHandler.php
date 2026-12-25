<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\MembershipRemoval;
use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Tenancy\Exception\TenantDeleting;
use GardenManager\Platform\Tenancy\Exception\TenantProvisioning;
use GardenManager\Platform\Tenancy\Exception\TenantProvisioningFailed;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class LeaveTenantCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private MembershipRepository $memberships,
        private MembershipRemoval $removal,
    ) {}

    /**
     * The tenant is locked first, as RemoveMemberCommandHandler does. No gate ran before, so an unknown tenant and one of
     * others answer alike, before the status of the tenant does.
     */
    public function __invoke(LeaveTenantCommand $command): void
    {
        $userId = PersonalPrincipal::idOf($command->principal);
        $tenant = $this->tenants->findForShare($command->tenantId);
        if (null === $tenant || null === $this->memberships->ofUser($command->tenantId, $userId)) {
            throw MembershipNotFound::ofUser($command->tenantId, $userId);
        }
        match ($tenant->status()) {
            TenantStatus::Active, TenantStatus::Suspended => null,
            TenantStatus::Provisioning => throw TenantProvisioning::tenant($command->tenantId),
            TenantStatus::Failed => throw TenantProvisioningFailed::tenant($command->tenantId),
            TenantStatus::Deleting => throw TenantDeleting::tenant($command->tenantId),
        };

        $this->removal->remove($command->principal, $command->tenantId, $userId);
    }
}
