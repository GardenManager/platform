<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;

/**
 * The facts of the Tenancy module in the outbox of identity, on the topic identity.events.v1. An organization belongs
 * to no tenant, so its creation and the grants and revocations of its admins are facts of the cell; the creation of a
 * tenant and of its owner membership happens outside any tenant and names that tenant.
 */
final readonly class OutboxTenancyEvents implements TenancyEvents
{
    public const string ORGANIZATION_CREATED = 'identity.organization.created.v1';
    public const string TENANT_CREATED = 'identity.tenant.created.v1';
    public const string MEMBERSHIP_CREATED = 'identity.membership.created.v1';
    public const string ORGANIZATION_ADMIN_GRANTED = 'identity.organization-admin.granted.v1';
    public const string ORGANIZATION_ADMIN_REVOKED = 'identity.organization-admin.revoked.v1';

    /**
     * The version of an aggregate its creation gives it.
     */
    private const int CREATED = 1;

    /**
     * The version of an organization admin its revocation, which removes it, gives it.
     */
    private const int REVOKED = 2;

    public function __construct(private OutboxEmitter $outbox) {}

    public function organizationCreated(Organization $organization): void
    {
        $this->outbox->emitWithoutTenant(self::ORGANIZATION_CREATED, $organization->id(), self::CREATED, [
            'personal' => null !== $organization->personalPrincipalId(),
        ]);
    }

    public function tenantCreated(Tenant $tenant): void
    {
        $this->outbox->emitIn($tenant->tenantId(), self::TENANT_CREATED, $tenant->tenantId(), self::CREATED, [
            'organizationId' => $tenant->organizationId()->toBase32(),
            'status' => $tenant->status()->value,
        ]);
    }

    public function membershipCreated(Membership $membership): void
    {
        $this->outbox->emitIn($membership->tenantId(), self::MEMBERSHIP_CREATED, $membership->id(), self::CREATED, [
            'userId' => $membership->userId()->toRfc4122(),
            'role' => $membership->role()->value,
        ]);
    }

    public function organizationAdminGranted(OrganizationAdmin $admin): void
    {
        $this->outbox->emitWithoutTenant(self::ORGANIZATION_ADMIN_GRANTED, $admin->id(), self::CREATED, self::ofAdmin($admin));
    }

    public function organizationAdminRevoked(OrganizationAdmin $admin): void
    {
        $this->outbox->emitWithoutTenant(self::ORGANIZATION_ADMIN_REVOKED, $admin->id(), self::REVOKED, self::ofAdmin($admin));
    }

    /**
     * @return array{organizationId: string, userId: string}
     */
    private static function ofAdmin(OrganizationAdmin $admin): array
    {
        return [
            'organizationId' => $admin->organizationId()->toBase32(),
            'userId' => $admin->userId()->toRfc4122(),
        ];
    }
}
