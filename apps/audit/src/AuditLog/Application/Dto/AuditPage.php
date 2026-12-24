<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Dto;

use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryFilter;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryPosition;
use InvalidArgumentException;

/**
 * Which page of an audit log is asked for: at most $limit entries that match the filter, newest first, the first page,
 * the page after the position $after or the page before the position $before.
 */
final readonly class AuditPage
{
    public const int DEFAULT_LIMIT = 50;
    public const int MAX_LIMIT = 100;

    public function __construct(
        public AuditEntryFilter $filter = new AuditEntryFilter(),
        public ?AuditEntryPosition $after = null,
        public ?AuditEntryPosition $before = null,
        public int $limit = self::DEFAULT_LIMIT,
    ) {
        if (null !== $after && null !== $before) {
            throw new InvalidArgumentException('A page of the audit log starts after an entry or ends before one, not both.');
        }
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException(sprintf('A page of the audit log holds 1 to %d entries, not %d.', self::MAX_LIMIT, $limit));
        }
    }
}
