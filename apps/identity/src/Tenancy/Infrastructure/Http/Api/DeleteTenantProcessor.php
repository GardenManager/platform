<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\DeleteTenantCommand;
use GardenManager\Identity\Tenancy\Application\Dto\DeleteTenantInput;
use GardenManager\Identity\Tenancy\Infrastructure\Tenancy\OperatedTenant;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;

/**
 * PUT /v1/organizations/{organizationId}/tenants/{id}/deletion: deletes the tenant for an admin of its organization.
 *
 * @implements ProcessorInterface<DeleteTenantInput, null>
 */
final readonly class DeleteTenantProcessor implements ProcessorInterface
{
    public function __construct(
        private OperatedTenant $tenant,
        private CurrentPrincipal $principal,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $tenantId = UriVariables::ulid($uriVariables, 'id');
        $this->tenant->dispatch($tenantId, new DeleteTenantCommand($this->principal->get(), UriVariables::ulid($uriVariables, 'organizationId'), $tenantId, $data->name));

        return null;
    }
}
