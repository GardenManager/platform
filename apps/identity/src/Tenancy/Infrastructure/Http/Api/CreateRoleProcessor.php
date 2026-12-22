<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\CreateRoleCommand;
use GardenManager\Identity\Tenancy\Application\Dto\CreateRoleInput;
use GardenManager\Identity\Tenancy\Application\Query\GetRoleQuery;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * POST /v1/tenants/{tenantId}/roles: creates a role of the tenant of the URL and answers it.
 *
 * @implements ProcessorInterface<CreateRoleInput, RoleResource>
 */
final readonly class CreateRoleProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): RoleResource
    {
        $principal = $this->principal->get();
        $tenantId = $this->tenant->tenantId();
        $roleId = Role::newId();
        $this->commands->dispatch(new CreateRoleCommand($principal, $tenantId, $roleId, $data->name, $data->permissions));

        return RoleResource::fromView($this->queries->ask(new GetRoleQuery($principal, $tenantId, $roleId)));
    }
}
