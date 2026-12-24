<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Command;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Appends the change an audit event reports to the audit log of its tenant, or of the cell for an event without one.
 */
#[NoPermissionRequired(reason: 'The audit consumer records what other services changed; the command that made the change checked its permission.')]
final readonly class RecordAuditEntryCommand implements Command
{
    /**
     * @param Ulid|null            $tenantId   the tenant of the event, null for a fact of the cell
     * @param string               $actor      the principal who made the change, user:<uuid> or service:<name>
     * @param string|null          $onBehalfOf the user a service acted for, user:<uuid>
     * @param Uuid|null            $resourceId the one resource, null for the read of a list
     * @param array<string, mixed> $before     the changed fields before the change, empty for a creation
     * @param array<string, mixed> $after      the changed fields after it, empty for a deletion
     * @param string               $traceId    the trace of the request that made the change
     */
    public function __construct(
        public Principal $principal,
        public ?Ulid $tenantId,
        public Ulid $sourceEventId,
        public DateTimeImmutable $occurredAt,
        public string $actor,
        public ?string $onBehalfOf,
        public AuditAction $action,
        public string $resourceType,
        public ?Uuid $resourceId,
        public array $before,
        public array $after,
        public string $traceId,
    ) {}
}
