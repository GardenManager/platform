<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class RoleLocked extends ProblemException
{
    public static function of(Ulid $tenantId, Ulid $roleId, DefaultRole $role): self
    {
        return new self(
            sprintf('Role %s is the default role %s of the tenant, which can be neither changed nor deleted.', $roleId, $role->value),
            ['tenant_id' => (string) $tenantId, 'role_id' => (string) $roleId, 'default_role' => $role->value],
        );
    }

    public function type(): string
    {
        return 'role-locked';
    }

    public function title(): string
    {
        return 'Default role';
    }

    public function status(): int
    {
        return 409;
    }
}
