<?php

declare(strict_types=1);

namespace GardenManager\Web\AuditLog\Application\View;

use DateTimeImmutable;
use Symfony\Component\Uid\Ulid;

/**
 * An entry of the audit log: who changed which resource how, when, and the trace of the request that changed it.
 */
final readonly class AuditEntry
{
    public const string CREATE = 'create';
    public const string UPDATE = 'update';
    public const string DELETE = 'delete';
    /** The value that audit records for a field whose value it does not keep. */
    public const string MASKED = '[masked]';

    /**
     * @param string                    $actor        the principal who acted: user:<principal id> or service:<name>
     * @param string|null               $onBehalfOf   the user a service acted for
     * @param string                    $action       create, update or delete
     * @param string                    $resourceType <service>.<resource>, such as identity.tenant
     * @param Ulid                      $resourceId   the id of the resource, which audit gives in its RFC 4122 form
     * @param array<string, mixed>|null $before       the changed fields before the change; null before a creation
     * @param array<string, mixed>|null $after        the changed fields after the change; null after a deletion
     * @param string                    $traceId      32 hexadecimal digits
     */
    public function __construct(
        public Ulid $id,
        public DateTimeImmutable $occurredAt,
        public string $actor,
        public ?string $onBehalfOf,
        public string $action,
        public string $resourceType,
        public Ulid $resourceId,
        public ?array $before,
        public ?array $after,
        public string $traceId,
    ) {}
}
