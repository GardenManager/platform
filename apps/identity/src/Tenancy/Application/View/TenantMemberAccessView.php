<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

/**
 * A member of a tenant with the roles it holds, itself or through its groups, and the permissions it has with the source
 * of each.
 */
final readonly class TenantMemberAccessView
{
    /**
     * @param list<HeldRoleView>       $roles
     * @param list<HeldPermissionView> $permissions in the order of the catalog
     */
    public function __construct(
        public TenantMemberView $member,
        public array $roles,
        public array $permissions,
    ) {}
}
