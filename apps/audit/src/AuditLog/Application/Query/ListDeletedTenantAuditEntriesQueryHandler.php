<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Query;

use GardenManager\Audit\AuditLog\Application\View\AuditEntriesView;
use GardenManager\Audit\AuditLog\Domain\Exception\DeletedTenantNotFound;
use GardenManager\Audit\AuditLog\Domain\Persistence\AuditEntryRepository;
use GardenManager\Audit\AuditLog\Domain\Persistence\DeletedTenantRepository;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryPosition;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListDeletedTenantAuditEntriesQueryHandler
{
    public function __construct(
        private DeletedTenantRepository $tenants,
        private AuditEntryRepository $entries,
    ) {}

    /**
     * @throws DeletedTenantNotFound also for a tenant that is still there, whose log its own members read
     */
    public function __invoke(ListDeletedTenantAuditEntriesQuery $query): AuditEntriesView
    {
        if (null === $this->tenants->find($query->tenantId)) {
            throw DeletedTenantNotFound::withId($query->tenantId);
        }

        return AuditEntryPages::read(
            $query->page,
            fn(?AuditEntryPosition $position, int $limit): array => $this->entries->newestOlderThan($query->tenantId, $query->page->filter, $position, $limit),
            fn(AuditEntryPosition $position, int $limit): array => $this->entries->oldestNewerThan($query->tenantId, $query->page->filter, $position, $limit),
        );
    }
}
