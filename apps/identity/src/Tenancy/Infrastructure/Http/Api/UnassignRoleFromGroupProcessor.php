<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\UnassignRoleFromGroupCommand;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * DELETE /v1/tenants/{tenantId}/roles/{roleId}/groups/{groupId}: takes the role back from the group.
 *
 * @implements ProcessorInterface<mixed, null>
 */
final readonly class UnassignRoleFromGroupProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $this->commands->dispatch(new UnassignRoleFromGroupCommand(
            $this->principal->get(),
            $this->tenant->tenantId(),
            UriVariables::ulid($uriVariables, 'roleId'),
            UriVariables::ulid($uriVariables, 'groupId'),
        ));

        return null;
    }
}
