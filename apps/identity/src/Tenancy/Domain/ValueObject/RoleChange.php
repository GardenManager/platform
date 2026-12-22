<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\ValueObject;

use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;

/**
 * What a change of a role did: whether it changed the role at all, and the permissions that it gave the role and took
 * from it.
 */
final readonly class RoleChange
{
    /**
     * @param list<RolePermission> $granted
     * @param list<RolePermission> $revoked
     */
    public function __construct(
        public bool $changed,
        public array $granted,
        public array $revoked,
    ) {}
}
