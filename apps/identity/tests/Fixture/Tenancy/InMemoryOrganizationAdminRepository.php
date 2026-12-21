<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationAdminRepository;
use Symfony\Component\Uid\Ulid;

final class InMemoryOrganizationAdminRepository implements OrganizationAdminRepository
{
    /**
     * @var list<OrganizationAdmin>
     */
    private array $admins = [];

    public function add(OrganizationAdmin $admin): void
    {
        $this->admins[] = $admin;
    }

    public function ofOrganizationForShare(Ulid $organizationId): array
    {
        return array_values(array_filter($this->admins, static fn(OrganizationAdmin $admin): bool => $admin->organizationId()->equals($organizationId)));
    }

    public function ofOrganizationForUpdate(Ulid $organizationId): array
    {
        return $this->ofOrganizationForShare($organizationId);
    }

    public function remove(OrganizationAdmin $admin): void
    {
        $this->admins = array_values(array_filter($this->admins, static fn(OrganizationAdmin $kept): bool => $kept !== $admin));
    }

    /**
     * @return list<OrganizationAdmin>
     */
    public function all(): array
    {
        return $this->admins;
    }
}
