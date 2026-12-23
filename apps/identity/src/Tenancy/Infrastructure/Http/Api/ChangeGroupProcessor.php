<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\ChangeGroupCommand;
use GardenManager\Identity\Tenancy\Application\Dto\ChangeGroupInput;
use GardenManager\Identity\Tenancy\Application\Query\GetGroupQuery;
use GardenManager\Platform\Api\Concurrency\ExpectedVersion;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * PATCH /v1/tenants/{tenantId}/groups/{id}: changes a group of the tenant of the URL and answers it.
 *
 * @implements ProcessorInterface<ChangeGroupInput, GroupResource>
 */
final readonly class ChangeGroupProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
        private ExpectedVersion $expected,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): GroupResource
    {
        $principal = $this->principal->get();
        $tenantId = $this->tenant->tenantId();
        $groupId = UriVariables::ulid($uriVariables, 'id');
        $this->commands->dispatch(new ChangeGroupCommand($principal, $tenantId, $groupId, $this->expected->get(), $data->name, $data->description));

        return GroupResource::fromView($this->queries->ask(new GetGroupQuery($principal, $tenantId, $groupId)));
    }
}
