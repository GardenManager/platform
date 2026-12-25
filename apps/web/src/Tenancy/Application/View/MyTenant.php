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
    public const string PROVISIONING = 'provisioning';
    public const string FAILED = 'failed';
    public const string ORGANIZATION_ADMIN = 'organization-admin';

    /**
     * @param string $status provisioning, failed, active, suspended or deleting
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
     * Whether it is being set up and becomes active by itself.
     */
    public function isPending(): bool
    {
        return self::PROVISIONING === $this->status;
    }

    /**
     * Whether it could not be set up; an operator of the cell may start that again.
     */
    public function hasFailed(): bool
    {
        return self::FAILED === $this->status;
    }

    /**
     * Whether the user reaches it only as an admin of its organization, without a membership.
     */
    public function isAdministered(): bool
    {
        return self::ORGANIZATION_ADMIN === $this->access;
    }
}
