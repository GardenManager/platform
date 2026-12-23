<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

/**
 * A member of a tenant with the groups it is in, the roles it holds, itself or through those groups, and the permissions
 * it has with the source of each.
 */
final readonly class TenantMemberAccessView
{
    /**
     * @param list<MemberGroupView>|null $groups in the order of their ids, null when they are not the principal's to see
     * @param list<HeldRoleView>       $roles
     * @param list<HeldPermissionView> $permissions in the order of the catalog
     */
    public function __construct(
        public TenantMemberView $member,
        public ?array $groups,
        public array $roles,
        public array $permissions,
    ) {}
}
