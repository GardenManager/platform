<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\AssignRoleToMemberCommand;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * PUT /v1/tenants/{tenantId}/roles/{roleId}/members/{userId}: assigns the role to the member.
 *
 * @implements ProcessorInterface<mixed, null>
 */
final readonly class AssignRoleToMemberProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $this->commands->dispatch(new AssignRoleToMemberCommand(
            $this->principal->get(),
            $this->tenant->tenantId(),
            UriVariables::ulid($uriVariables, 'roleId'),
            UserVariable::of($uriVariables),
        ));

        return null;
    }
}
