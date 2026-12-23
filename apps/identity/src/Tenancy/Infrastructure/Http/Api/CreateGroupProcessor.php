<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\CreateGroupCommand;
use GardenManager\Identity\Tenancy\Application\Dto\CreateGroupInput;
use GardenManager\Identity\Tenancy\Application\Query\GetGroupQuery;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * POST /v1/tenants/{tenantId}/groups: creates a group of the tenant of the URL and answers it.
 *
 * @implements ProcessorInterface<CreateGroupInput, GroupResource>
 */
final readonly class CreateGroupProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): GroupResource
    {
        $principal = $this->principal->get();
        $tenantId = $this->tenant->tenantId();
        $groupId = Group::newId();
        $this->commands->dispatch(new CreateGroupCommand($principal, $tenantId, $groupId, $data->name, $data->description));

        return GroupResource::fromView($this->queries->ask(new GetGroupQuery($principal, $tenantId, $groupId)));
    }
}
