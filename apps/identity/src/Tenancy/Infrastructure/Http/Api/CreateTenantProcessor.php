<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\CreateTenantCommand;
use GardenManager\Identity\Tenancy\Application\Dto\CreateTenantInput;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;

/**
 * POST /v1/organizations/{organizationId}/tenants: creates an active tenant of the organization. The answer holds the
 * values of the command, because row-level security hides the new tenant from this request.
 *
 * @implements ProcessorInterface<CreateTenantInput, TenantResource>
 */
final readonly class CreateTenantProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private CurrentPrincipal $principal,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): TenantResource
    {
        $organizationId = UriVariables::ulid($uriVariables, 'organizationId');
        $tenantId = Tenant::newId();
        $name = trim($data->name);

        $this->commands->dispatch(new CreateTenantCommand($this->principal->get(), $organizationId, $tenantId, $name));

        return new TenantResource((string) $tenantId, (string) $organizationId, $name);
    }
}
