<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\ValueObject;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Domain\Entity\AuditEntry;
use Symfony\Component\Uid\Ulid;

/**
 * The place of an entry in an audit log, newest first: by the time of its change, and by its id among the entries of
 * the same second.
 */
final readonly class AuditEntryPosition
{
    public function __construct(
        public DateTimeImmutable $occurredAt,
        public Ulid $id,
    ) {}

    public static function of(AuditEntry $entry): self
    {
        return new self($entry->occurredAt(), $entry->id());
    }
}
