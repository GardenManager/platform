<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use GardenManager\Identity\Tenancy\Domain\ValueObject\AccessibleTenant;
use Symfony\Component\Uid\Ulid;

/**
 * A tenant of the principal: $access is member when the principal has a membership of it, organization-admin when it
 * reaches it only as an admin of its organization.
 */
final readonly class MyTenantView
{
    public function __construct(
        public Ulid $id,
        public string $name,
        public string $status,
        public string $access,
    ) {}

    public static function of(AccessibleTenant $accessible): self
    {
        $tenant = $accessible->tenant;

        return new self($tenant->tenantId(), $tenant->name(), $tenant->status()->value, $accessible->access->value);
    }
}
