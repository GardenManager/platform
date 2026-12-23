<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class RoleAssignmentNotFound extends ProblemException
{
    public static function toUser(Ulid $tenantId, Ulid $roleId, Uuid $userId): self
    {
        return new self(
            sprintf('Role %s is not assigned to user %s.', $roleId, $userId->toRfc4122()),
            ['tenant_id' => (string) $tenantId, 'role_id' => (string) $roleId, 'user_id' => $userId->toRfc4122()],
        );
    }

    public static function toGroup(Ulid $tenantId, Ulid $roleId, Ulid $groupId): self
    {
        return new self(
            sprintf('Role %s is not assigned to group %s.', $roleId, $groupId),
            ['tenant_id' => (string) $tenantId, 'role_id' => (string) $roleId, 'group_id' => (string) $groupId],
        );
    }

    public function type(): string
    {
        return 'role-assignment-not-found';
    }

    public function title(): string
    {
        return 'Role assignment not found';
    }

    public function status(): int
    {
        return 404;
    }
}
