<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class RoleFull extends ProblemException
{
    public static function of(Ulid $tenantId, Ulid $roleId): self
    {
        return new self(
            sprintf('Role %s is assigned to %d members and groups, the most a role takes; assign it to a group and add members to that.', $roleId, RoleAssignment::MAX_PER_ROLE),
            ['tenant_id' => (string) $tenantId, 'role_id' => (string) $roleId],
        );
    }

    public function type(): string
    {
        return 'role-full';
    }

    public function title(): string
    {
        return 'Role full';
    }

    public function status(): int
    {
        return 409;
    }
}
