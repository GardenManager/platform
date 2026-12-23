<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\TenantGroups;
use GardenManager\Identity\Tenancy\Application\View\GroupsView;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListGroupsQueryHandler
{
    public function __construct(
        private TenantGroups $groups,
    ) {}

    public function __invoke(ListGroupsQuery $query): GroupsView
    {
        return $this->groups->page($query->tenantId, $query->after, $query->before);
    }
}
