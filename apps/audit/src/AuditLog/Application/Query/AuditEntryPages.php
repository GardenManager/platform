<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Query;

use Closure;
use GardenManager\Audit\AuditLog\Application\Dto\AuditPage;
use GardenManager\Audit\AuditLog\Application\View\AuditEntriesView;
use GardenManager\Audit\AuditLog\Application\View\AuditEntryView;
use GardenManager\Audit\AuditLog\Domain\Entity\LogEntry;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryPosition;

/**
 * Reads a page of an audit log, and whether there is one after and before it.
 */
final class AuditEntryPages
{
    /**
     * @param Closure(?AuditEntryPosition, int): list<LogEntry> $newestOlderThan
     * @param Closure(AuditEntryPosition, int): list<LogEntry>  $oldestNewerThan
     */
    public static function read(AuditPage $request, Closure $newestOlderThan, Closure $oldestNewerThan): AuditEntriesView
    {
        $limit = $request->limit;
        if (null !== $request->before) {
            $entries = $oldestNewerThan($request->before, $limit + 1);
            $page = array_reverse(array_slice($entries, 0, $limit));
            $first = $page[0] ?? null;
            $last = [] === $page ? null : $page[count($page) - 1];
            $hasPrevious = count($entries) > $limit;
            $hasNext = null !== $last && [] !== $newestOlderThan(AuditEntryPosition::of($last), 1);
        } else {
            $entries = $newestOlderThan($request->after, $limit + 1);
            $page = array_slice($entries, 0, $limit);
            $first = $page[0] ?? null;
            $last = [] === $page ? null : $page[count($page) - 1];
            $hasNext = count($entries) > $limit;
            $hasPrevious = null !== $request->after && null !== $first && [] !== $oldestNewerThan(AuditEntryPosition::of($first), 1);
        }

        return new AuditEntriesView(
            array_map(AuditEntryView::of(...), $page),
            $hasNext && null !== $last ? AuditEntryPosition::of($last) : null,
            $hasPrevious && null !== $first ? AuditEntryPosition::of($first) : null,
        );
    }
}
