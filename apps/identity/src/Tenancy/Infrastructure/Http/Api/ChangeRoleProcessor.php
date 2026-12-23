<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\ChangeRoleCommand;
use GardenManager\Identity\Tenancy\Application\Dto\ChangeRoleInput;
use GardenManager\Identity\Tenancy\Application\Query\GetRoleQuery;
use GardenManager\Platform\Api\Concurrency\ExpectedVersion;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * PATCH /v1/tenants/{tenantId}/roles/{id}: changes a role of the tenant of the URL and answers it.
 *
 * @implements ProcessorInterface<ChangeRoleInput, RoleResource>
 */
final readonly class ChangeRoleProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
        private ExpectedVersion $expected,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): RoleResource
    {
        $principal = $this->principal->get();
        $tenantId = $this->tenant->tenantId();
        $roleId = UriVariables::ulid($uriVariables, 'id');
        $this->commands->dispatch(new ChangeRoleCommand($principal, $tenantId, $roleId, $this->expected->get(), $data->name, $data->permissions));

        return RoleResource::fromView($this->queries->ask(new GetRoleQuery($principal, $tenantId, $roleId)));
    }
}
