<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Platform\Audit\Attribute as Audit;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * An entry of the audit log of a tenant: who changed which resource how and when, in which trace, from which audit
 * event. Its table is partitioned by the month of the change, and only its owner changes or deletes an entry.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_entry')]
#[Audit\NotAudited(reason: 'An entry is the audit log itself; it records the changes of the other services, never its own.')]
final class AuditEntry
{
    private const string TRACE_ID = '/^(?!0{32}$)[0-9a-f]{32}$/D';

    /**
     * @param array<string, mixed>|null $beforeValues
     * @param array<string, mixed>|null $afterValues
     */
    private function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $tenantId,
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $id,
        // The primary key of the table also holds it, as its partitions require.
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private DateTimeImmutable $occurredAt,
        #[ORM\Column(type: 'ulid')]
        private Ulid $sourceEventId,
        #[ORM\Column(type: Types::STRING, length: 255)]
        private string $actor,
        #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
        private ?string $onBehalfOf,
        #[ORM\Column(type: Types::STRING, length: 255, enumType: AuditAction::class)]
        private AuditAction $action,
        #[ORM\Column(type: Types::STRING, length: 255)]
        private string $resourceType,
        #[ORM\Column(type: 'uuid', nullable: true)]
        private ?Uuid $resourceId,
        #[ORM\Column(type: Types::JSONB, nullable: true)]
        private ?array $beforeValues,
        #[ORM\Column(type: Types::JSONB, nullable: true)]
        private ?array $afterValues,
        #[ORM\Column(type: Types::STRING, length: 32)]
        private string $traceId,
    ) {}

    public static function newId(): Ulid
    {
        return new Ulid();
    }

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
        Ulid $tenantId,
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
        if (1 !== preg_match(self::TRACE_ID, $traceId)) {
            throw new InvalidArgumentException(sprintf('"%s" is no trace id.', $traceId));
        }

        return new self(
            $tenantId,
            $id,
            $occurredAt,
            $sourceEventId,
            $actor,
            $onBehalfOf,
            $action,
            $resourceType,
            $resourceId,
            [] === $before ? null : $before,
            [] === $after ? null : $after,
            $traceId,
        );
    }

    public function tenantId(): Ulid
    {
        return $this->tenantId;
    }

    public function id(): Ulid
    {
        return $this->id;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function sourceEventId(): Ulid
    {
        return $this->sourceEventId;
    }

    public function actor(): string
    {
        return $this->actor;
    }

    public function onBehalfOf(): ?string
    {
        return $this->onBehalfOf;
    }

    public function action(): AuditAction
    {
        return $this->action;
    }

    public function resourceType(): string
    {
        return $this->resourceType;
    }

    public function resourceId(): ?Uuid
    {
        return $this->resourceId;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function beforeValues(): ?array
    {
        return $this->beforeValues;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function afterValues(): ?array
    {
        return $this->afterValues;
    }

    public function traceId(): string
    {
        return $this->traceId;
    }
}
