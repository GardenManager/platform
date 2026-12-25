<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use GardenManager\Identity\Tenancy\Domain\ValueObject\RoleAssignees;
use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use LogicException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class InMemoryRoleAssignmentRepository implements RoleAssignmentRepository
{
    /**
     * @var list<RoleAssignment>
     */
    private array $assignments = [];

    /**
     * @param RoleAssignees|null $counted what every role is assigned to, in place of the assignments in memory
     */
    public function __construct(
        private readonly ?RoleAssignees $counted = null,
    ) {}

    public function add(RoleAssignment $assignment): void
    {
        $this->assignments[] = $assignment;
    }

    public function findForShare(Ulid $tenantId, Ulid $assignmentId): ?RoleAssignment
    {
        return $this->matching($tenantId, static fn(RoleAssignment $assignment): bool => $assignment->id()->equals($assignmentId))[0] ?? null;
    }

    public function ofTenant(Ulid $tenantId, int $limit): array
    {
        return array_slice($this->matching($tenantId, static fn(): bool => true), 0, $limit);
    }

    public function toMemberForUpdate(Ulid $tenantId, Ulid $roleId, Uuid $userId): ?RoleAssignment
    {
        return array_find($this->ofRoleForUpdate($tenantId, $roleId), static fn(RoleAssignment $assignment): bool => $userId->equals($assignment->userId()));
    }

    public function toGroupForUpdate(Ulid $tenantId, Ulid $roleId, Ulid $groupId): ?RoleAssignment
    {
        return array_find($this->ofRoleForUpdate($tenantId, $roleId), static fn(RoleAssignment $assignment): bool => $groupId->equals($assignment->group()?->id()));
    }

    public function assigneesOf(Ulid $tenantId, Ulid $roleId): RoleAssignees
    {
        $assignments = $this->ofRoleForUpdate($tenantId, $roleId);
        $users = count(array_filter($assignments, static fn(RoleAssignment $assignment): bool => null !== $assignment->userId()));

        return $this->counted ?? new RoleAssignees($users, count($assignments) - $users);
    }

    public function ofRoleForUpdate(Ulid $tenantId, Ulid $roleId): array
    {
        return $this->matching($tenantId, static fn(RoleAssignment $assignment): bool => $assignment->role()->id()->equals($roleId));
    }

    public function ofRoleForShare(Ulid $tenantId, Ulid $roleId): array
    {
        return $this->ofRoleForUpdate($tenantId, $roleId);
    }

    public function ofMemberForUpdate(Ulid $tenantId, Uuid $userId): array
    {
        return $this->matching($tenantId, static fn(RoleAssignment $assignment): bool => $userId->equals($assignment->userId()));
    }

    public function ofGroupForUpdate(Ulid $tenantId, Ulid $groupId): array
    {
        return $this->ofGroup($tenantId, $groupId);
    }

    public function ofGroup(Ulid $tenantId, Ulid $groupId): array
    {
        return $this->matching($tenantId, static fn(RoleAssignment $assignment): bool => $groupId->equals($assignment->group()?->id()));
    }

    public function reaching(Ulid $tenantId, Uuid $userId): array
    {
        throw new LogicException('The assignments in memory know no members of groups.');
    }

    public function ofRoleAfter(Ulid $tenantId, Ulid $roleId, ?Ulid $after, int $limit): array
    {
        $assignments = array_filter($this->ofRoleForUpdate($tenantId, $roleId), static fn(RoleAssignment $assignment): bool => null === $after || $assignment->id()->toString() > $after->toString());

        return array_slice(array_values($assignments), 0, $limit);
    }

    public function ofRoleBefore(Ulid $tenantId, Ulid $roleId, Ulid $before, int $limit): array
    {
        $assignments = array_filter($this->ofRoleForUpdate($tenantId, $roleId), static fn(RoleAssignment $assignment): bool => $assignment->id()->toString() < $before->toString());

        return array_slice(array_reverse($assignments), 0, $limit);
    }

    public function remove(RoleAssignment $assignment): void
    {
        $this->assignments = array_values(array_filter($this->assignments, static fn(RoleAssignment $kept): bool => $kept !== $assignment));
    }

    public function removeAll(Ulid $tenantId, Ulid $roleId): void
    {
        array_map($this->remove(...), $this->ofRoleForUpdate($tenantId, $roleId));
    }

    /**
     * @return list<RoleAssignment>
     */
    #[CrossTenant(reason: 'A test reads every assignment it stored in memory.')]
    public function all(): array
    {
        return $this->assignments;
    }

    /**
     * @param callable(RoleAssignment): bool $matches
     *
     * @return list<RoleAssignment> in the order of their ids
     */
    private function matching(Ulid $tenantId, callable $matches): array
    {
        $assignments = array_values(array_filter($this->assignments, static fn(RoleAssignment $assignment): bool => $assignment->tenantId()->equals($tenantId) && $matches($assignment)));
        usort($assignments, static fn(RoleAssignment $a, RoleAssignment $b): int => $a->id()->toString() <=> $b->id()->toString());

        return $assignments;
    }
}
