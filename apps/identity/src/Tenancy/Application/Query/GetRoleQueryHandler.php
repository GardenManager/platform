<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\RoleView;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetRoleQueryHandler
{
    public function __construct(
        private RoleRepository $roles,
    ) {}

    public function __invoke(GetRoleQuery $query): RoleView
    {
        return RoleView::of($this->roles->find($query->tenantId, $query->roleId) ?? throw RoleNotFound::withId($query->tenantId, $query->roleId));
    }
}
