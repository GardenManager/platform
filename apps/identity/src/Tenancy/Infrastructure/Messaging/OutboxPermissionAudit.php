<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\TenancyTuples;
use GardenManager\Platform\Audit\AccessAuditEmitter;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;

/**
 * The relation of the tuple a membership grants, as audit.permission.changed.v1 of its tenant in the outbox of identity.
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

    private static function relationOf(Membership $membership): string
    {
        return TenancyTuples::of($membership)->relation;
    }

    private static function tenantOf(Membership $membership): ObjectReference
    {
        return new ObjectReference('tenant', $membership->tenantId());
    }
}
