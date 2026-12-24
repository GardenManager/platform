<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Audit\AuditLog\Application\Query\ListCellAuditEntriesQuery;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * GET /v1/cell/audit-entries: a page of the audit log of the cell, whose id is its CELL_NAMESPACE.
 *
 * @implements ProviderInterface<AuditEntriesResource>
 */
final readonly class CellAuditEntriesProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        #[Autowire(env: 'CELL_NAMESPACE')]
        private string $cellNamespace,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AuditEntriesResource
    {
        return AuditEntriesResource::fromView($this->queries->ask(new ListCellAuditEntriesQuery(
            $this->principal->get(),
            Uuid::fromString($this->cellNamespace),
            AuditPageRequest::of($operation),
        )));
    }
}
