<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Audit\AuditLog\Application\Query\ListAuditEntriesQuery;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * GET /v1/tenants/{tenantId}/audit-entries: a page of the audit log of the tenant of the URL.
 *
 * @implements ProviderInterface<AuditEntriesResource>
 */
final readonly class AuditEntriesProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AuditEntriesResource
    {
        return AuditEntriesResource::fromView($this->queries->ask(new ListAuditEntriesQuery(
            $this->principal->get(),
            $this->tenant->tenantId(),
            AuditPageRequest::of($operation),
        )));
    }
}
