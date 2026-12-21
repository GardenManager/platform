<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\RevokeOrganizationAdminCommand;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;

/**
 * DELETE /v1/organizations/{organizationId}/admins/{userId}: takes the admin of the organization away from the user.
 *
 * @implements ProcessorInterface<mixed, null>
 */
final readonly class RevokeOrganizationAdminProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private CurrentPrincipal $principal,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $this->commands->dispatch(new RevokeOrganizationAdminCommand(
            $this->principal->get(),
            UriVariables::ulid($uriVariables, 'organizationId'),
            OrganizationAdminUser::of($uriVariables),
        ));

        return null;
    }
}
