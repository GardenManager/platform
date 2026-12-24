<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\View;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Domain\Entity\AuditEntry;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * An entry of an audit log: who changed which resource how and when, in which trace. An empty side of the values, before
 * a creation or after a deletion, is null.
 */
final readonly class AuditEntryView
{
    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public function __construct(
        public Ulid $id,
        public DateTimeImmutable $occurredAt,
        public string $actor,
        public ?string $onBehalfOf,
        public string $action,
        public string $resourceType,
        public ?Uuid $resourceId,
        public ?array $before,
        public ?array $after,
        public string $traceId,
    ) {}

    public static function of(AuditEntry $entry): self
    {
        return new self(
            $entry->id(),
            $entry->occurredAt(),
            $entry->actor(),
            $entry->onBehalfOf(),
            $entry->action()->value,
            $entry->resourceType(),
            $entry->resourceId(),
            $entry->beforeValues(),
            $entry->afterValues(),
            $entry->traceId(),
        );
    }
}
