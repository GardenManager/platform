<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Domain\Entity\CellBootstrap;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\TenancyTuples;
use GardenManager\Platform\Audit\Access\TenantObject;
use GardenManager\Platform\Audit\Access\Userset;
use GardenManager\Platform\Audit\AccessAuditEmitter;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use LogicException;
use Symfony\Component\Uid\Ulid;

/**
 * The relation of the tuple that a membership grants, or a permission of a role, as audit.permission.changed.v1 of the
 * tenant, and that of an organization admin or the operator of the cell as audit.cell-permission.changed.v1 of the cell,
 * in the outbox of identity.
 */
final readonly class OutboxPermissionAudit implements PermissionAudit
{
    public function __construct(private AccessAuditEmitter $audit) {}

    public function granted(Membership $membership): void
    {
        $this->audit->granted($membership->tenantId(), Principal::user($membership->userId()), self::relationOf($membership), self::tenantOf($membership));
    }

    public function revoked(Membership $membership): void
    {
        $this->audit->revoked($membership->tenantId(), Principal::user($membership->userId()), self::relationOf($membership), self::tenantOf($membership));
    }

    public function grantedToRole(Role $role, array $permissions): void
    {
        foreach ($permissions as $permission) {
            $this->audit->granted($role->tenantId(), self::assigneesOf($role), $permission->value, new ObjectReference('tenant', $role->tenantId()));
        }
    }

    public function revokedFromRole(Role $role, array $permissions): void
    {
        foreach ($permissions as $permission) {
            $this->audit->revoked($role->tenantId(), self::assigneesOf($role), $permission->value, new ObjectReference('tenant', $role->tenantId()));
        }
    }

    public function assigned(RoleAssignment $assignment): void
    {
        $this->audit->granted($assignment->tenantId(), self::assigneeOf($assignment), TenancyTuples::of($assignment)->relation, self::roleOf($assignment));
    }

    public function unassigned(RoleAssignment $assignment): void
    {
        $this->audit->revoked($assignment->tenantId(), self::assigneeOf($assignment), TenancyTuples::of($assignment)->relation, self::roleOf($assignment));
    }

    public function joinedGroup(GroupMember $member): void
    {
        $this->audit->granted($member->tenantId(), Principal::user($member->userId()), TenancyTuples::of($member)->relation, self::groupOf($member));
    }

    public function leftGroup(GroupMember $member): void
    {
        $this->audit->revoked($member->tenantId(), Principal::user($member->userId()), TenancyTuples::of($member)->relation, self::groupOf($member));
    }

    public function organizationAdminGranted(OrganizationAdmin $admin): void
    {
        $this->audit->granted(null, Principal::user($admin->userId()), TenancyTuples::of($admin)->relation, self::organizationOf($admin));
    }

    public function organizationAdminRevoked(OrganizationAdmin $admin): void
    {
        $this->audit->revoked(null, Principal::user($admin->userId()), TenancyTuples::of($admin)->relation, self::organizationOf($admin));
    }

    public function cellOperatorGranted(CellBootstrap $cell): void
    {
        $operator = $cell->operatorId() ?? throw new LogicException('The cell has no operator.');
        $this->audit->granted(null, Principal::user($operator), TenancyTuples::of($cell)->relation, new ObjectReference('cell', $cell->cellNamespace()));
    }

    private static function relationOf(Membership $membership): string
    {
        return TenancyTuples::of($membership)->relation;
    }

    /**
     * The subject of TenancyTuples::roleAssignees().
     */
    private static function assigneesOf(Role $role): Userset
    {
        return new Userset('role', $role->tenantId(), $role->id(), 'assignee');
    }

    /**
     * The subject of TenancyTuples::ofRoleAssignment().
     */
    private static function assigneeOf(RoleAssignment $assignment): Principal|Userset
    {
        $assignee = $assignment->assignee();

        return $assignee instanceof Ulid ? new Userset('group', $assignment->tenantId(), $assignee, 'member') : Principal::user($assignee);
    }

    /**
     * The object of TenancyTuples::ofRoleAssignment().
     */
    private static function roleOf(RoleAssignment $assignment): TenantObject
    {
        return new TenantObject('role', $assignment->tenantId(), $assignment->role()->id());
    }

    /**
     * The object of TenancyTuples::ofGroupMember().
     */
    private static function groupOf(GroupMember $member): TenantObject
    {
        return new TenantObject('group', $member->tenantId(), $member->group()->id());
    }

    private static function organizationOf(OrganizationAdmin $admin): ObjectReference
    {
        return new ObjectReference('organization', $admin->organizationId());
    }

    private static function tenantOf(Membership $membership): ObjectReference
    {
        return new ObjectReference('tenant', $membership->tenantId());
    }
}
