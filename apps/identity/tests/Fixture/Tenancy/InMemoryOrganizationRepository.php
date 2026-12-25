<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationRepository;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Organizations in memory. $racedBy is a personal organization that a concurrent sign-up stores just before the next
 * addPersonal() of its principal, which then loses.
 */
final class InMemoryOrganizationRepository implements OrganizationRepository
{
    /**
     * @var array<string, Organization>
     */
    private array $organizations = [];

    public ?Organization $racedBy = null;
    public bool $ownsTenant = false;

    public function add(Organization $organization): void
    {
        $this->organizations[$organization->id()->toString()] = $organization;
    }

    public function addPersonal(Organization $organization): bool
    {
        if (null !== $this->racedBy) {
            $this->add($this->racedBy);
            $this->racedBy = null;
        }
        $principalId = $organization->personalPrincipalId();
        if (null === $principalId || null !== $this->findPersonal($principalId)) {
            return false;
        }
        $this->add($organization);

        return true;
    }

    public function find(Ulid $organizationId): ?Organization
    {
        return $this->organizations[$organizationId->toString()] ?? null;
    }

    public function findForUpdate(Ulid $organizationId): ?Organization
    {
        return $this->find($organizationId);
    }

    public function removeWithoutTenants(Organization $organization): bool
    {
        if ($this->ownsTenant) {
            return false;
        }
        unset($this->organizations[$organization->id()->toString()]);

        return true;
    }

    public function findPersonal(Uuid $principalId): ?Organization
    {
        foreach ($this->organizations as $organization) {
            if ($organization->personalPrincipalId()?->equals($principalId) ?? false) {
                return $organization;
            }
        }

        return null;
    }

    /**
     * @return list<Organization>
     */
    public function all(): array
    {
        return array_values($this->organizations);
    }
}
