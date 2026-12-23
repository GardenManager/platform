<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\UserProfiles;
use GardenManager\Identity\Tenancy\Application\View\TenantMemberView;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListTenantOwnersQueryHandler
{
    public function __construct(
        private MembershipRepository $memberships,
        private UserProfiles $profiles,
    ) {}

    /**
     * @return list<TenantMemberView>
     */
    public function __invoke(ListTenantOwnersQuery $query): array
    {
        return $this->profiles->attach($query->principal, $this->memberships->ownersOfTenant($query->tenantId), TenantMemberView::of(...));
    }
}
