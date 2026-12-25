<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\DeleteAnyTenantCommand;
use GardenManager\Identity\Tenancy\Application\Dto\DeleteTenantInput;
use GardenManager\Identity\Tenancy\Infrastructure\Tenancy\OperatedTenant;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * PUT /v1/cell/tenants/{id}/deletion: deletes the tenant for the operator of the cell.
 *
 * @implements ProcessorInterface<DeleteTenantInput, null>
 */
final readonly class DeleteAnyTenantProcessor implements ProcessorInterface
{
    public function __construct(
        private OperatedTenant $tenant,
        private CurrentPrincipal $principal,
        #[Autowire(env: 'CELL_NAMESPACE')]
        private string $cellNamespace,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $tenantId = UriVariables::ulid($uriVariables, 'id');
        $this->tenant->dispatch($tenantId, new DeleteAnyTenantCommand($this->principal->get(), Uuid::fromString($this->cellNamespace), $tenantId, $data->name));

        return null;
    }
}
