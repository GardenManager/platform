<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

/**
 * A member of a tenant with the roles and the permissions it holds.
 */
final readonly class MemberAccess
{
    /**
     * @param list<HeldRole>       $roles
     * @param list<HeldPermission> $permissions
     */
    public function __construct(
        public TenantMember $member,
        public array $roles,
        public array $permissions,
    ) {}
}
