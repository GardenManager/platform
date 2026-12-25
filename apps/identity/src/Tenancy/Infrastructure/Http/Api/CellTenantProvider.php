<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Tenancy\Application\Query\GetCellTenantQuery;
use GardenManager\Identity\Tenancy\Infrastructure\Tenancy\OperatedTenant;
use GardenManager\Platform\Api\Audit\ReadReport;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Audit\Read\SensitiveReads;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Persistence\TenantTransaction;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * GET /v1/cell/tenants/{id}: a tenant for the operator of the cell, whose audit log records the read.
 *
 * @implements ProviderInterface<CellTenantResource>
 */
final readonly class CellTenantProvider implements ProviderInterface
{
    public function __construct(
        private OperatedTenant $tenant,
        private CurrentPrincipal $principal,
        private TenantTransaction $transaction,
        private SensitiveReads $reads,
        #[Autowire(env: 'CELL_NAMESPACE')]
        private string $cellNamespace,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): CellTenantResource
    {
        $tenantId = UriVariables::ulid($uriVariables, 'id');
        $view = $this->tenant->ask($tenantId, new GetCellTenantQuery($this->principal->get(), Uuid::fromString($this->cellNamespace), $tenantId));
        $this->transaction->run(fn() => $this->reads->record(new ReadReport([$tenantId], resourceId: $tenantId)));

        return CellTenantResource::fromView($view);
    }
}
