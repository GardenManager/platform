<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Application\View\HeldPermissionView;
use GardenManager\Identity\Tenancy\Application\View\HeldRoleView;
use GardenManager\Identity\Tenancy\Application\View\PermissionSourceView;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;

/**
 * The permissions of a tenant that the rows give a member, each with its sources: what the model of contracts/authz
 * derives from the tuples of the same rows, so that the answer is what OpenFGA answers.
 */
final class EffectivePermissions
{
    /**
     * What every member may do.
     */
    private const array OF_MEMBERS = ['can_view_tenant'];

    /**
     * What an admin of the organization alone may do, and an owner of the tenant may not.
     */
    private const array OF_ORGANIZATION_ADMINS = ['can_delete_tenant'];

    /**
     * Permissions that follow from holding one of others.
     */
    private const array IMPLIED = [
        'can_view_members' => ['can_manage_members', 'can_manage_groups', 'can_manage_roles'],
    ];

    /**
     * @param list<RoleAssignment> $assignments every one through which the member holds a role
     *
     * @return list<HeldPermissionView> in the order of the catalog
     */
    public static function of(Membership $membership, bool $organizationAdmin, array $assignments): array
    {
        $ofOrganization = $organizationAdmin ? [new PermissionSourceView(PermissionSourceView::ORGANIZATION_ADMIN)] : [];
        $admin = [...MembershipRole::Owner === $membership->role() ? [new PermissionSourceView(PermissionSourceView::OWNER)] : [], ...$ofOrganization];
        $held = [];
        foreach (TenantPermissionCatalog::PERMISSIONS as $permission) {
            $sources = in_array($permission, self::OF_ORGANIZATION_ADMINS, true) ? $ofOrganization : $admin;
            if (in_array($permission, self::OF_MEMBERS, true) && MembershipRole::Member === $membership->role()) {
                $sources[] = new PermissionSourceView(PermissionSourceView::MEMBER);
            }
            foreach ($assignments as $assignment) {
                if ([] !== array_intersect(array_column($assignment->role()->permissions(), 'value'), self::IMPLIED[$permission] ?? [$permission])) {
                    $sources[] = new PermissionSourceView(PermissionSourceView::ROLE, HeldRoleView::of($assignment));
                }
            }
            if ([] !== $sources) {
                $held[] = new HeldPermissionView($permission, $sources);
            }
        }

        return $held;
    }
}
