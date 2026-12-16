<?php

declare(strict_types=1);

namespace GardenManager\Web\AuditLog\Application\View;

/**
 * A page of the audit log of a tenant, newest first, with the opaque cursors of the next and the previous page, null
 * at the ends.
 */
final readonly class AuditEntries
{
    /**
     * @param list<AuditEntry> $items
     */
    public function __construct(
        public array $items,
        public ?string $next = null,
        public ?string $previous = null,
    ) {}
}
