<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Query;

use GardenManager\Audit\AuditLog\Application\View\AuditEntriesView;
use GardenManager\Audit\AuditLog\Domain\Persistence\AuditEntryRepository;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryPosition;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListAuditEntriesQueryHandler
{
    public function __construct(
        private AuditEntryRepository $entries,
    ) {}

    public function __invoke(ListAuditEntriesQuery $query): AuditEntriesView
    {
        return AuditEntryPages::read(
            $query->page,
            fn(?AuditEntryPosition $position, int $limit): array => $this->entries->newestOlderThan($query->tenantId, $query->page->filter, $position, $limit),
            fn(AuditEntryPosition $position, int $limit): array => $this->entries->oldestNewerThan($query->tenantId, $query->page->filter, $position, $limit),
        );
    }
}
