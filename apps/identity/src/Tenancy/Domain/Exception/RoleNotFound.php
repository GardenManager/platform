<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class RoleNotFound extends ProblemException
{
    public static function withId(Ulid $tenantId, Ulid $roleId): self
    {
        return new self(
            sprintf('Role %s does not exist in tenant %s.', $roleId, $tenantId),
            ['tenant_id' => (string) $tenantId, 'role_id' => (string) $roleId],
        );
    }

    public function type(): string
    {
        return 'role-not-found';
    }

    public function title(): string
    {
        return 'Role not found';
    }

    public function status(): int
    {
        return 404;
    }
}
