<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\CreateOrganizationCommand;
use GardenManager\Identity\Tenancy\Application\Dto\CreateOrganizationInput;
use GardenManager\Identity\Tenancy\Application\Query\GetOrganizationQuery;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;

/**
 * POST /v1/organizations: creates an organization without a tenant.
 *
 * @implements ProcessorInterface<CreateOrganizationInput, OrganizationResource>
 */
final readonly class CreateOrganizationProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private AccessTokenClaims $claims,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): OrganizationResource
    {
        $principal = $this->principal->get();
        $organizationId = Organization::newId();

        $this->commands->dispatch(new CreateOrganizationCommand($principal, $organizationId, $data->name, $this->claims->emailVerified()));

        return OrganizationResource::fromView($this->queries->ask(new GetOrganizationQuery($principal, $organizationId)));
    }
}
