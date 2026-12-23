<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\TenantMembers;
use GardenManager\Identity\Tenancy\Application\View\TenantMembersView;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListTenantMembersQueryHandler
{
    public function __construct(
        private TenantMembers $members,
    ) {}

    public function __invoke(ListTenantMembersQuery $query): TenantMembersView
    {
        return null === $query->search
            ? $this->members->page($query->principal, $query->tenantId, $query->after, $query->before)
            : $this->members->search($query->principal, $query->tenantId, $query->search, $query->after, $query->before);
    }
}
