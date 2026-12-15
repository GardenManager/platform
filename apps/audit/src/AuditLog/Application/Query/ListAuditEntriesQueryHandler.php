<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Query;

use GardenManager\Audit\AuditLog\Application\View\AuditEntriesView;
use GardenManager\Audit\AuditLog\Application\View\AuditEntryView;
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
        $tenantId = $query->tenantId;
        $filter = $query->filter;
        $limit = $query->limit;

        if (null !== $query->before) {
            $entries = $this->entries->oldestNewerThan($tenantId, $filter, $query->before, $limit + 1);
            $page = array_reverse(array_slice($entries, 0, $limit));
            $first = $page[0] ?? null;
            $last = [] === $page ? null : $page[count($page) - 1];
            $hasPrevious = count($entries) > $limit;
            $hasNext = null !== $last && [] !== $this->entries->newestOlderThan($tenantId, $filter, AuditEntryPosition::of($last), 1);
        } else {
            $entries = $this->entries->newestOlderThan($tenantId, $filter, $query->after, $limit + 1);
            $page = array_slice($entries, 0, $limit);
            $first = $page[0] ?? null;
            $last = [] === $page ? null : $page[count($page) - 1];
            $hasNext = count($entries) > $limit;
            $hasPrevious = null !== $query->after && null !== $first && [] !== $this->entries->oldestNewerThan($tenantId, $filter, AuditEntryPosition::of($first), 1);
        }

        return new AuditEntriesView(
            array_map(AuditEntryView::of(...), $page),
            $hasNext && null !== $last ? AuditEntryPosition::of($last) : null,
            $hasPrevious && null !== $first ? AuditEntryPosition::of($first) : null,
        );
    }
}
