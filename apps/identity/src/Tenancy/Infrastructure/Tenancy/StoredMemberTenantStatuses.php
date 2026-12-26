<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Tenancy;

use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationAdminRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\PrincipalType;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\Status\MemberTenantStatuses;
use GardenManager\Platform\Tenancy\Status\TenantStatus;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The status of a tenant for a user with a membership of it and for an admin of its organization, as the rows of identity
 * tell, read in a transaction of its own.
 */
final readonly class StoredMemberTenantStatuses implements MemberTenantStatuses
{
    public function __construct(
        private CurrentPrincipal $principal,
        private TenantTransaction $transaction,
        private TenantRepository $tenants,
        private MembershipRepository $memberships,
        private OrganizationAdminRepository $admins,
    ) {}

    public function statusForMember(Ulid $tenantId): ?TenantStatus
    {
        $principal = $this->principal->get();
        if (PrincipalType::User !== $principal->type) {
            return null;
        }
        $userId = Uuid::fromString($principal->id);

        return $this->transaction->run(function () use ($tenantId, $userId): ?TenantStatus {
            $tenant = $this->tenants->find($tenantId);
            if (null === $tenant || (null === $this->memberships->ofUser($tenantId, $userId) && null === $this->admins->ofUser($tenant->organizationId(), $userId))) {
                return null;
            }

            return TenantStatus::from($tenant->status()->value);
        }, readOnly: true);
    }
}
