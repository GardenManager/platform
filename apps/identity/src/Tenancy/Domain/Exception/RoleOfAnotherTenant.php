<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;

final class RoleOfAnotherTenant extends ProblemException
{
    /**
     * A role or a group, whose id its tenant scopes as `<tenant id>/<id>`, granted access in another tenant.
     */
    public static function granting(string $grant): self
    {
        return new self(sprintf('%s grants access in a tenant to a role or group of another tenant.', $grant), ['grant' => $grant]);
    }

    public function type(): string
    {
        return 'role-of-another-tenant';
    }

    public function title(): string
    {
        return 'Role of another tenant';
    }

    public function status(): int
    {
        return 422;
    }
}
