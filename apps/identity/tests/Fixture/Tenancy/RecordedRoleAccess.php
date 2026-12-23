<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Application\AccessRepair;
use GardenManager\Identity\Tenancy\Application\RoleAccess;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\TenancyTuples;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use LogicException;
use Symfony\Component\Uid\Ulid;

/**
 * What a handler did with the access of roles, in order, each with the principal and the permissions or the tuple
 * of the assignment; a sync is refused.
 */
final class RecordedRoleAccess implements RoleAccess
{
    /** @var list<array{string, string, list<string>}> */
    private array $recorded = [];

    public function grantAfterCommit(Principal $actor, Role $role, array $permissions): void
    {
        $this->record('grant', $actor, $permissions);
    }

    public function revokeNow(Principal $actor, Role $role, array $permissions): void
    {
        $this->record('revoke', $actor, $permissions);
    }

    public function removeNow(Principal $actor, Role $role): void
    {
        $this->record('remove', $actor, $role->permissions());
    }

    public function assignAfterCommit(Principal $actor, RoleAssignment $assignment): void
    {
        $this->recorded[] = ['assign', (string) $actor, [TenancyTuples::of($assignment)->toString()]];
    }

    public function unassignNow(Principal $actor, RoleAssignment ...$assignments): void
    {
        foreach ($assignments as $assignment) {
            $this->recorded[] = ['unassign', (string) $actor, [TenancyTuples::of($assignment)->toString()]];
        }
    }

    public function syncRole(Ulid $tenantId, Ulid $roleId): AccessRepair
    {
        throw new LogicException('A handler of the unit tests syncs no role.');
    }

    /**
     * @return list<array{string, string, list<string>}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    /**
     * @param list<RolePermission> $permissions
     */
    private function record(string $what, Principal $actor, array $permissions): void
    {
        if ([] !== $permissions) {
            $this->recorded[] = [$what, (string) $actor, array_column($permissions, 'value')];
        }
    }
}
