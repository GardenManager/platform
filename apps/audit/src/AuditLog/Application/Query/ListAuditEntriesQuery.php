<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Query;

use GardenManager\Audit\AuditLog\Application\View\AuditEntriesView;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryFilter;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryPosition;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;

/**
 * A page of at most $limit entries of the audit log of the tenant that match the filter, newest first: the first page,
 * the page after the position $after or the page before the position $before.
 *
 * @implements Query<AuditEntriesView>
 */
#[RequiresPermission('can_view_audit_log')]
final readonly class ListAuditEntriesQuery implements Query
{
    public const int DEFAULT_LIMIT = 50;
    public const int MAX_LIMIT = 100;

    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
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
