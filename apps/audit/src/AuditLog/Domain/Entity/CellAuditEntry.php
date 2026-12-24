<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * An entry of the audit log of the cell, which belongs to no tenant and shows only outside every tenant. Its table is
 * partitioned as that of the tenants, and only its owner changes or deletes an entry.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cell_audit_entry')]
#[Audit\NotAudited(reason: 'An entry is the audit log itself; it records the changes of the other services, never its own.')]
final class CellAuditEntry extends LogEntry
{
    /**
     * The entry of the audit event $sourceEventId. Empty values, before a creation or after a deletion, are none.
     *
     * @param string               $actor      the principal who acted, user:<uuid> or service:<name>
     * @param string|null          $onBehalfOf the user a service acted for, user:<uuid>
     * @param Uuid|null            $resourceId the one resource, null for the read of a list
     * @param array<string, mixed> $before     the changed fields before the change
     * @param array<string, mixed> $after      the changed fields after it
     * @param string               $traceId    the trace of the request that made the change, 32 lowercase hex digits
     */
    public static function record(
        Ulid $id,
        Ulid $sourceEventId,
        DateTimeImmutable $occurredAt,
        string $actor,
        ?string $onBehalfOf,
        AuditAction $action,
        string $resourceType,
        ?Uuid $resourceId,
        array $before,
        array $after,
        string $traceId,
    ): self {
        return new self($id, $occurredAt, $sourceEventId, $actor, $onBehalfOf, $action, $resourceType, $resourceId, $before, $after, $traceId);
    }
}
