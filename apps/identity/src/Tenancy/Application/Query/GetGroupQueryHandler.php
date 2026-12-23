<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\GroupView;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetGroupQueryHandler
{
    public function __construct(
        private GroupRepository $groups,
    ) {}

    public function __invoke(GetGroupQuery $query): GroupView
    {
        return GroupView::of($this->groups->find($query->tenantId, $query->groupId) ?? throw GroupNotFound::withId($query->tenantId, $query->groupId));
    }
}
