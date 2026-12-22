<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class RoleNameTaken extends ProblemException
{
    public static function of(Ulid $tenantId, string $name): self
    {
        return new self(
            sprintf('Another role of the tenant is named "%s".', $name),
            ['tenant_id' => (string) $tenantId, 'name' => $name],
        );
    }

    public function type(): string
    {
        return 'role-name-taken';
    }

    public function title(): string
    {
        return 'Role name taken';
    }

    public function status(): int
    {
        return 409;
    }
}
