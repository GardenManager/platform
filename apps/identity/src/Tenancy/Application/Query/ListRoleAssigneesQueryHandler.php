<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\IdPage;
use GardenManager\Identity\Tenancy\Application\UserProfiles;
use GardenManager\Identity\Tenancy\Application\View\RoleAssigneesView;
use GardenManager\Identity\Tenancy\Application\View\RoleAssigneeView;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListRoleAssigneesQueryHandler
{
    public const int PAGE_SIZE = 50;

    public function __construct(
        private RoleRepository $roles,
        private RoleAssignmentRepository $assignments,
        private UserProfiles $profiles,
        private int $pageSize = self::PAGE_SIZE,
    ) {}

    public function __invoke(ListRoleAssigneesQuery $query): RoleAssigneesView
    {
        $this->roles->find($query->tenantId, $query->roleId) ?? throw RoleNotFound::withId($query->tenantId, $query->roleId);
        $page = IdPage::read(
            $query->after,
            $query->before,
            $this->pageSize,
            fn(?Ulid $after, int $limit): array => $this->assignments->ofRoleAfter($query->tenantId, $query->roleId, $after, $limit),
            fn(Ulid $before, int $limit): array => $this->assignments->ofRoleBefore($query->tenantId, $query->roleId, $before, $limit),
            static fn(RoleAssignment $assignment): Ulid => $assignment->id(),
        );
        $users = array_values(array_filter(array_map(static fn(RoleAssignment $assignment): ?Uuid => $assignment->userId(), $page->items)));
        $profiles = $this->profiles->of($query->principal, $users);
        $assignees = $this->assignments->assigneesOf($query->tenantId, $query->roleId);

        return new RoleAssigneesView(
            array_map(static function (RoleAssignment $assignment) use ($profiles): RoleAssigneeView {
                $profile = $profiles[$assignment->userId()?->toRfc4122() ?? ''] ?? null;

                return new RoleAssigneeView($assignment->userId(), $assignment->group()?->id(), $assignment->group()?->name() ?? $profile?->displayName, $profile?->email);
            }, $page->items),
            $assignees->users,
            $assignees->groups,
            $page->nextAfter,
            $page->previousBefore,
        );
    }
}
