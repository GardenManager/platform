<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

/**
 * A member of a tenant with the groups it is in and the roles and the permissions it holds.
 */
final readonly class MemberAccess
{
    /**
     * @param list<AssignedGroup>  $groups      empty also for a user who manages neither the members nor the groups
     * @param list<HeldRole>       $roles
     * @param list<HeldPermission> $permissions
     */
    public function __construct(
        public TenantMember $member,
        public array $groups,
        public array $roles,
        public array $permissions,
    ) {}

    /**
     * Whether the member administers the organization of the tenant, and so keeps the tenant without the membership.
     */
    public function administersTheOrganization(): bool
    {
        return array_any($this->permissions, static fn(HeldPermission $held): bool => array_any($held->sources, static fn(PermissionSource $source): bool => PermissionSource::ORGANIZATION_ADMIN === $source->type));
    }

    /**
     * @return list<AssignedRole> each role once, however many ways the member holds it
     */
    public function distinctRoles(): array
    {
        $roles = [];
        foreach ($this->roles as $held) {
            $roles[(string) $held->role->id] = $held->role;
        }

        return array_values($roles);
    }
}
