<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Application\View;

use Symfony\Component\Translation\TranslatableMessage;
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
    public const string SUSPENDED = 'suspended';
    public const string DELETING = 'deleting';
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
     * Why it takes no request, for a user who asked for a page of it.
     */
    public function refusal(): TranslatableMessage
    {
        return self::refusalOf($this->status);
    }

    /**
     * Why a tenant in the status takes no request; null for a tenant that is none of the user's.
     */
    public static function refusalOf(?string $status): TranslatableMessage
    {
        return match ($status) {
            self::SUSPENDED => new TranslatableMessage('tenant.suspended', domain: 'tenancy'),
            self::DELETING => new TranslatableMessage('tenant.deleting', domain: 'tenancy'),
            default => new TranslatableMessage('tenant.unavailable', domain: 'tenancy'),
        };
    }

    /**
     * Whether the user reaches it only as an admin of its organization, without a membership.
     */
    public function isAdministered(): bool
    {
        return self::ORGANIZATION_ADMIN === $this->access;
    }
}
