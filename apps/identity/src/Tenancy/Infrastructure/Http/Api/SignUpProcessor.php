<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\SignUpCommand;
use GardenManager\Identity\Tenancy\Application\Query\GetPersonalOrganizationQuery;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;

/**
 * POST /v1/me/sign-up: the personal organization of the principal, created with its tenant on the first call. Both
 * are named after the display name of the access token, else its email.
 *
 * @implements ProcessorInterface<null, OrganizationResource>
 */
final readonly class SignUpProcessor implements ProcessorInterface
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

        $this->commands->dispatch(new SignUpCommand(
            $principal,
            Organization::newId(),
            Tenant::newId(),
            $this->claims->personalName(),
            $this->claims->emailVerified(),
        ));

        return OrganizationResource::fromView($this->queries->ask(new GetPersonalOrganizationQuery($principal)));
    }
}
