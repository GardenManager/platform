<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Authorization;

use GardenManager\Identity\Tenancy\Domain\Entity\CellBootstrap;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleOfAnotherTenant;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use LogicException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The authorization tuples that the rows of the Tenancy module grant, in the model of contracts/authz. identity owns
 * the relations of OWNED: no other code writes them, and a sync or the reconcile deletes one that no row grants.
 */
final class TenancyTuples
{
    /**
     * The relations of each type whose tuples identity owns, besides the permissions of RolePermission on a tenant.
     */
    public const array OWNED = [
        'cell' => ['operator'],
        'group' => ['tenant', 'member'],
        'organization' => ['admin', 'member'],
        'role' => ['tenant', 'assignee'],
        'tenant' => ['organization', 'owner', 'member'],
    ];

    /**
     * Types whose ids their tenant scopes: `<type>:<tenant id>/<id>`.
     */
    private const array TENANT_SCOPED = ['role', 'group'];

    public static function of(Tenant|Membership|OrganizationAdmin|CellBootstrap|Group|GroupMember|RoleAssignment $row): TupleKey
    {
        return match (true) {
            $row instanceof Tenant => self::ofTenant($row->tenantId(), $row->organizationId()),
            $row instanceof Membership => self::ofMembership($row->tenantId(), $row->userId(), $row->role()),
            $row instanceof OrganizationAdmin => self::ofOrganizationAdmin($row->organizationId(), $row->userId()),
            $row instanceof CellBootstrap => self::ofCellOperator($row->cellNamespace(), $row->operatorId() ?? throw new LogicException('The cell has no operator.')),
            $row instanceof Group => self::tenantOfGroup($row->tenantId(), $row->id()),
            $row instanceof RoleAssignment => self::ofRoleAssignment($row->tenantId(), $row->role()->id(), $row->assignee()),
            default => self::ofGroupMember($row->tenantId(), $row->group()->id(), $row->userId()),
        };
    }

    /**
     * The organization of the tenant, whose admins administer the tenant.
     */
    public static function ofTenant(Ulid $tenantId, Ulid $organizationId): TupleKey
    {
        return new TupleKey(self::organization($organizationId), 'organization', self::tenant($tenantId));
    }

    public static function ofMembership(Ulid $tenantId, Uuid $userId, MembershipRole $role): TupleKey
    {
        $relation = match ($role) {
            MembershipRole::Owner => 'owner',
            MembershipRole::Member => 'member',
        };

        return new TupleKey((string) Principal::user($userId), $relation, self::tenant($tenantId));
    }

    /**
     * The tuples of every role that the membership has not got.
     *
     * @return list<TupleKey>
     */
    public static function ofOtherRoles(Membership $membership): array
    {
        $others = array_filter(MembershipRole::cases(), static fn(MembershipRole $role): bool => $role !== $membership->role());

        return array_map(static fn(MembershipRole $role): TupleKey => self::ofMembership($membership->tenantId(), $membership->userId(), $role), array_values($others));
    }

    public static function ofOrganizationAdmin(Ulid $organizationId, Uuid $userId): TupleKey
    {
        return new TupleKey((string) Principal::user($userId), 'admin', self::organization($organizationId));
    }

    public static function ofCellOperator(Uuid $cellId, Uuid $userId): TupleKey
    {
        return new TupleKey((string) Principal::user($userId), 'operator', self::cell($cellId));
    }

    /**
     * The tenant of the role.
     */
    public static function tenantOfRole(Ulid $tenantId, Ulid $roleId): TupleKey
    {
        return new TupleKey(self::tenant($tenantId), 'tenant', self::role($tenantId, $roleId));
    }

    /**
     * A permission of the tenant that the assignees of a role hold.
     *
     * @throws RoleOfAnotherTenant when the role belongs to another tenant
     */
    public static function rolePermission(Ulid $tenantId, RolePermission $permission, Ulid $roleTenantId, Ulid $roleId): TupleKey
    {
        $tuple = new TupleKey(self::roleAssignees($roleTenantId, $roleId), $permission->value, self::tenant($tenantId));
        self::assertOneTenant($tuple);

        return $tuple;
    }

    /**
     * The permissions that the assignees of a role of the tenant hold.
     *
     * @param list<RolePermission> $permissions
     *
     * @return list<TupleKey>
     */
    public static function rolePermissions(Ulid $tenantId, Ulid $roleId, array $permissions): array
    {
        return array_map(static fn(RolePermission $permission): TupleKey => self::rolePermission($tenantId, $permission, $tenantId, $roleId), $permissions);
    }

    /**
     * The tenant of the role and the permissions its assignees hold.
     *
     * @return list<TupleKey>
     */
    public static function ofRole(Role $role): array
    {
        return [self::tenantOfRole($role->tenantId(), $role->id()), ...self::rolePermissions($role->tenantId(), $role->id(), $role->permissions())];
    }

    /**
     * The tenant of the group.
     */
    public static function tenantOfGroup(Ulid $tenantId, Ulid $groupId): TupleKey
    {
        return new TupleKey(self::tenant($tenantId), 'tenant', self::group($tenantId, $groupId));
    }

    public static function ofGroupMember(Ulid $tenantId, Ulid $groupId, Uuid $userId): TupleKey
    {
        return new TupleKey((string) Principal::user($userId), 'member', self::group($tenantId, $groupId));
    }

    /**
     * A member of the tenant, by the principal id, or the members of a group of it, by the id of the group, as assignees
     * of the role.
     */
    public static function ofRoleAssignment(Ulid $tenantId, Ulid $roleId, Uuid|Ulid $assignee): TupleKey
    {
        return new TupleKey($assignee instanceof Ulid ? self::groupMembers($tenantId, $assignee) : (string) Principal::user($assignee), 'assignee', self::role($tenantId, $roleId));
    }

    public static function groupMembers(Ulid $tenantId, Ulid $groupId): string
    {
        return self::group($tenantId, $groupId) . '#member';
    }

    public static function group(Ulid $tenantId, Ulid $groupId): string
    {
        return sprintf('group:%s/%s', $tenantId, $groupId);
    }

    public static function role(Ulid $tenantId, Ulid $roleId): string
    {
        return sprintf('role:%s/%s', $tenantId, $roleId);
    }

    /**
     * The users and the members of the groups that a role is assigned to.
     */
    public static function roleAssignees(Ulid $tenantId, Ulid $roleId): string
    {
        return self::role($tenantId, $roleId) . '#assignee';
    }

    public static function tenant(Ulid $tenantId): string
    {
        return (string) new ObjectReference('tenant', $tenantId);
    }

    public static function organization(Ulid $organizationId): string
    {
        return (string) new ObjectReference('organization', $organizationId);
    }

    public static function cell(Uuid $cellId): string
    {
        return (string) new ObjectReference('cell', $cellId);
    }

    public static function isOwned(TupleKey $tuple): bool
    {
        $type = strstr($tuple->object, ':', true);

        return false !== $type
            && (in_array($tuple->relation, self::OWNED[$type] ?? [], true) || ('tenant' === $type && null !== RolePermission::tryFrom($tuple->relation)));
    }

    /**
     * Refuses a tuple that names more than one tenant, such as a permission of one tenant for a role of another, or a
     * role or group whose id names no tenant.
     *
     * @throws RoleOfAnotherTenant
     */
    public static function assertOneTenant(TupleKey $tuple): void
    {
        $tenants = [];
        foreach ([$tuple->user, $tuple->object] as $side) {
            $reference = strstr($side, '#', true);
            [$type, $id] = explode(':', false === $reference ? $side : $reference, 2) + ['', ''];
            if ('tenant' === $type) {
                $tenants[] = self::canonical($id);
            } elseif (in_array($type, self::TENANT_SCOPED, true)) {
                $scope = explode('/', $id, 2);
                if (2 !== count($scope) || !Ulid::isValid($scope[0], \Symfony\Component\Uid\Ulid::FORMAT_BASE_32) || '' === $scope[1]) {
                    throw RoleOfAnotherTenant::granting($tuple->toString());
                }
                $tenants[] = self::canonical($scope[0]);
            }
        }
        if (count(array_unique($tenants)) > 1) {
            throw RoleOfAnotherTenant::granting($tuple->toString());
        }
    }

    private static function canonical(string $tenantId): string
    {
        return Ulid::isValid($tenantId, \Symfony\Component\Uid\Ulid::FORMAT_BASE_32) ? Ulid::fromString($tenantId)->toBase32() : $tenantId;
    }
}
