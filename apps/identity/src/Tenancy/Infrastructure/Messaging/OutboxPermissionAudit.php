<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\TenancyTuples;
use GardenManager\Platform\Audit\Access\Userset;
use GardenManager\Platform\Audit\AccessAuditEmitter;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;

/**
 * The relation of the tuple that a membership grants, or a permission of a role, as audit.permission.changed.v1 of the
 * tenant in the outbox of identity.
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

    private static function tenantOf(Membership $membership): ObjectReference
    {
        return new ObjectReference('tenant', $membership->tenantId());
    }
}
