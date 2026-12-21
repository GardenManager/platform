<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class InMemoryMembershipRepository implements MembershipRepository
{
    /**
     * @var list<Membership>
     */
    private array $memberships = [];

    public function add(Membership $membership): void
    {
        $this->memberships[] = $membership;
    }

    public function ofTenantForShare(Ulid $tenantId): array
    {
        return array_values(array_filter($this->memberships, static fn(Membership $membership): bool => $membership->tenantId()->equals($tenantId)));
    }

    /**
     * @return list<Membership>
     */
    #[CrossTenant(reason: 'A test reads every membership it stored in memory.')]
    public function all(): array
    {
        return $this->memberships;
    }

    /**
     * @return list<string> the tenants in which the user has a membership, as canonical ULIDs
     */
    #[CrossTenant(reason: 'The tenants of a user span tenants.')]
    public function tenantsOf(Uuid $userId): array
    {
        $tenants = [];
        foreach ($this->memberships as $membership) {
            if ($membership->userId()->equals($userId)) {
                $tenants[] = $membership->tenantId()->toString();
            }
        }

        return $tenants;
    }
}
