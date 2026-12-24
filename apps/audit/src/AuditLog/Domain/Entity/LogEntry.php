<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * What an entry of the audit log of a tenant and one of the cell have in common: who changed which resource how and when,
 * in which trace, from which audit event.
 */
#[ORM\MappedSuperclass]
abstract class LogEntry
{
    private const string TRACE_ID = '/^(?!0{32}$)[0-9a-f]{32}$/D';

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: Types::JSONB, nullable: true)]
    private ?array $beforeValues;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: Types::JSONB, nullable: true)]
    private ?array $afterValues;

    /**
     * Empty values, before a creation or after a deletion, are none.
     *
     * @param string               $actor      the principal who acted, user:<uuid> or service:<name>
     * @param string|null          $onBehalfOf the user a service acted for, user:<uuid>
     * @param Uuid|null            $resourceId the one resource, null for the read of a list
     * @param array<string, mixed> $before     the changed fields before the change
     * @param array<string, mixed> $after      the changed fields after it
     * @param string               $traceId    the trace of the request that made the change, 32 lowercase hex digits
     */
    protected function __construct(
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
        array $before,
        array $after,
        #[ORM\Column(type: Types::STRING, length: 32)]
        private string $traceId,
    ) {
        if (1 !== preg_match(self::TRACE_ID, $traceId)) {
            throw new InvalidArgumentException(sprintf('"%s" is no trace id.', $traceId));
        }
        $this->beforeValues = [] === $before ? null : $before;
        $this->afterValues = [] === $after ? null : $after;
    }

    public static function newId(): Ulid
    {
        return new Ulid();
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
