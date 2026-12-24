<?php

declare(strict_types=1);

namespace GardenManager\Web\AuditLog\Application\View;

use DateTimeImmutable;
use Symfony\Component\Uid\Ulid;

/**
 * An entry of the audit log: who changed which resource how, who was denied a request on it or who granted or revoked a
 * relation on it, who read what, or who entered the tenant, when, and the trace of the request.
 */
final readonly class AuditEntry
{
    public const string CREATE = 'create';
    public const string UPDATE = 'update';
    public const string DELETE = 'delete';
    public const string ACCESS_DENIED = 'access-denied';
    public const string GRANT = 'grant';
    public const string REVOKE = 'revoke';
    public const string SENSITIVE_READ = 'sensitive-read';
    public const string READ = 'read';
    public const string TENANT_SWITCH = 'tenant-switch';
    /** The value that audit records for a field whose value it does not keep. */
    public const string MASKED = '[masked]';

    /**
     * @param string                    $actor        the principal who acted: user:<principal id> or service:<name>
     * @param string|null               $onBehalfOf   the user a service acted for
     * @param string                    $action       create, update, delete, access-denied, grant, revoke, sensitive-read, read or tenant-switch
     * @param string                    $resourceType <service>.<resource>, such as identity.tenant
     * @param Ulid|null                 $resourceId   the id of the resource, which audit gives in its RFC 4122 form; null for the read of a list
     * @param array<string, mixed>|null $before       the changed fields before the change; null before a creation, a denial, a grant and a read, and for a switch of the tenant
     * @param array<string, mixed>|null $after        the changed fields after the change; null after a deletion and a revocation, and for a switch of the tenant; for a read its route, filter, count and ids
     * @param string                    $traceId      32 hexadecimal digits
     */
    public function __construct(
        public Ulid $id,
        public DateTimeImmutable $occurredAt,
        public string $actor,
        public ?string $onBehalfOf,
        public string $action,
        public string $resourceType,
        public ?Ulid $resourceId,
        public ?array $before,
        public ?array $after,
        public string $traceId,
    ) {}

    public function isRead(): bool
    {
        return self::SENSITIVE_READ === $this->action || self::READ === $this->action;
    }
}
