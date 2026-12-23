<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Ulid;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListMembershipTenantsQueryHandler
{
    public function __construct(
        private MembershipRepository $memberships,
    ) {}

    /**
     * @return list<Ulid>
     */
    public function __invoke(ListMembershipTenantsQuery $query): array
    {
        return $this->memberships->tenantIdsOf(PersonalPrincipal::idOf($query->principal));
    }
}
