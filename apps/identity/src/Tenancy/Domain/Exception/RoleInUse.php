<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Identity\Tenancy\Domain\ValueObject\RoleAssignees;
use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class RoleInUse extends ProblemException
{
    public static function by(Ulid $tenantId, Ulid $roleId, RoleAssignees $assignees): self
    {
        return new self(
            sprintf('Role %s is assigned to %d user(s) and %d group(s), who would lose its permissions; confirm=true deletes it with its assignments.', $roleId, $assignees->users, $assignees->groups),
            ['tenant_id' => (string) $tenantId, 'role_id' => (string) $roleId, 'users' => $assignees->users, 'groups' => $assignees->groups],
        );
    }

    public function type(): string
    {
        return 'role-in-use';
    }

    public function title(): string
    {
        return 'Role in use';
    }

    public function status(): int
    {
        return 409;
    }
}
