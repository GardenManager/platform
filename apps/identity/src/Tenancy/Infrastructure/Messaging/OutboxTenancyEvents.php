<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;

/**
 * The facts of the Tenancy module in the outbox of identity, on the topic identity.events.v1. An organization belongs
 * to no tenant, so its creation is a fact of the cell; the creation of a tenant and of its owner membership happens
 * outside any tenant and names that tenant.
 */
final readonly class OutboxTenancyEvents implements TenancyEvents
{
    public const string ORGANIZATION_CREATED = 'identity.organization.created.v1';
    public const string TENANT_CREATED = 'identity.tenant.created.v1';
    public const string MEMBERSHIP_CREATED = 'identity.membership.created.v1';

    /**
     * The version of an aggregate its creation gives it.
     */
    private const int CREATED = 1;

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
}
