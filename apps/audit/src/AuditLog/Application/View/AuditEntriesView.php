<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\View;

use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryPosition;

/**
 * A page of an audit log, newest first: the next page holds the entries older than $nextAfter, the previous one those
 * newer than $previousBefore, each null when there is no such page.
 */
final readonly class AuditEntriesView
{
    /**
     * @param list<AuditEntryView> $items
     */
    public function __construct(
        public array $items,
        public ?AuditEntryPosition $nextAfter,
        public ?AuditEntryPosition $previousBefore,
    ) {}
}
