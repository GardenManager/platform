<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Application\View;

use Symfony\Component\Uid\Ulid;

/**
 * A tenant of the signed-in user, as identity lists it: one of their memberships, or one that they reach only as an
 * admin of its organization.
 */
final readonly class MyTenant
{
    public const string ACTIVE = 'active';
    public const string ORGANIZATION_ADMIN = 'organization-admin';

    /**
     * @param string $status provisioning, active, suspended or deleting
     * @param string $access member or organization-admin
     */
    public function __construct(
        public Ulid $id,
        public string $name,
        public string $status,
        public string $access,
    ) {}

    /**
     * Whether its pages can be opened: the APIs refuse a tenant in any other status.
     */
    public function isActive(): bool
    {
        return self::ACTIVE === $this->status;
    }

    /**
     * Whether the user reaches it only as an admin of its organization, without a membership.
     */
    public function isAdministered(): bool
    {
        return self::ORGANIZATION_ADMIN === $this->access;
    }
}
