<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\ValueObject;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditKind;
use InvalidArgumentException;
use Symfony\Component\Uid\Uuid;

/**
 * The entries of an audit log that match every criterion given; null matches every entry. The time range is the
 * instants from $from on and before $to.
 */
final readonly class AuditEntryFilter
{
    /**
     * @param string|null $actor the principal who acted, user:<uuid> or service:<name>
     */
    public function __construct(
        public ?string $actor = null,
        public ?AuditAction $action = null,
        public ?string $resourceType = null,
        public ?Uuid $resourceId = null,
        public ?DateTimeImmutable $from = null,
        public ?DateTimeImmutable $to = null,
        public ?AuditKind $kind = null,
    ) {
        if (null !== $from && null !== $to && $from >= $to) {
            throw new InvalidArgumentException('The time range of a filter ends after it starts.');
        }
    }
}
