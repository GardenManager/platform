<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\ResumeTenantCommand;
use GardenManager\Identity\Tenancy\Infrastructure\Tenancy\OperatedTenant;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * DELETE /v1/cell/tenants/{id}/suspension: makes the tenant active again.
 *
 * @implements ProcessorInterface<mixed, null>
 */
final readonly class ResumeTenantProcessor implements ProcessorInterface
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
        $this->tenant->dispatch($tenantId, new ResumeTenantCommand($this->principal->get(), Uuid::fromString($this->cellNamespace), $tenantId));

        return null;
    }
}
