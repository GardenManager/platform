<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Persistence;

use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use Symfony\Component\Uid\Ulid;

#[TenantLess(reason: 'An organization is not tenant data: it owns tenants.')]
interface OrganizationRepository
{
    public function add(Organization $organization): void;

    public function find(Ulid $organizationId): ?Organization;
}
