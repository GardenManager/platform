<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\RemoveGroupMemberCommand;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * DELETE /v1/tenants/{tenantId}/groups/{groupId}/members/{userId}: takes the user out of the group.
 *
 * @implements ProcessorInterface<mixed, null>
 */
final readonly class RemoveGroupMemberProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $this->commands->dispatch(new RemoveGroupMemberCommand(
            $this->principal->get(),
            $this->tenant->tenantId(),
            UriVariables::ulid($uriVariables, 'groupId'),
            UserVariable::of($uriVariables),
        ));

        return null;
    }
}
