<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Audit\AuditLog\Application\Query\ListDeletedTenantAuditEntriesQuery;
use GardenManager\Audit\AuditLog\Application\View\AuditEntriesView;
use GardenManager\Platform\Api\Audit\ReadReport;
use GardenManager\Platform\Api\Audit\ReadReportProcessor;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Audit\Read\SensitiveReads;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * GET /v1/cell/deleted-tenants/{id}/audit-entries: a page of the audit log of a tenant that was deleted. Row-level
 * security shows it only to a transaction that began inside the tenant, so the route has no request transaction. The read,
 * and a denial, are facts of the cell: the request is outside the tenant again before either is recorded.
 *
 * @implements ProviderInterface<AuditEntriesResource>
 */
final readonly class DeletedTenantAuditEntriesProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $context,
        private TenantTransaction $transaction,
        private SensitiveReads $reads,
        #[Autowire(env: 'CELL_NAMESPACE')]
        private string $cellNamespace,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AuditEntriesResource
    {
        $tenantId = UriVariables::ulid($uriVariables, 'id');
        $query = new ListDeletedTenantAuditEntriesQuery($this->principal->get(), Uuid::fromString($this->cellNamespace), $tenantId, AuditPageRequest::of($operation));
        $page = AuditEntriesResource::fromView($this->inside($tenantId, $query));
        $this->transaction->run(fn() => $this->reads->record(new ReadReport($page->readIds(), ReadReportProcessor::parameters($operation))));

        return $page;
    }

    private function inside(Ulid $tenantId, ListDeletedTenantAuditEntriesQuery $query): AuditEntriesView
    {
        $this->context->reset();
        $this->context->enter($tenantId);
        try {
            return $this->transaction->run(fn(): AuditEntriesView => $this->queries->ask($query), readOnly: true);
        } finally {
            $this->context->reset();
            $this->context->enterTenantLess('The request', 'It reads the audit log of a deleted tenant from outside of it.');
        }
    }
}
