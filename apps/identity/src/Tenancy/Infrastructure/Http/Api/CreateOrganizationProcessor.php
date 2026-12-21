<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use DateTimeInterface;
use GardenManager\Identity\Tenancy\Application\Command\CreateOrganizationCommand;
use GardenManager\Identity\Tenancy\Application\Dto\CreateOrganizationInput;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use Psr\Clock\ClockInterface;

/**
 * POST /v1/organizations: creates an organization without a tenant and answers with the values it was created with,
 * since nothing grants the principal a permission on it before the request commits.
 *
 * @implements ProcessorInterface<CreateOrganizationInput, OrganizationResource>
 */
final readonly class CreateOrganizationProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private CurrentPrincipal $principal,
        private AccessTokenClaims $claims,
        private ClockInterface $clock,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): OrganizationResource
    {
        $organizationId = Organization::newId();
        $createdAt = $this->clock->now();

        $this->commands->dispatch(new CreateOrganizationCommand($this->principal->get(), $organizationId, $data->name, $this->claims->emailVerified(), $createdAt));

        return new OrganizationResource((string) $organizationId, trim($data->name), false, $createdAt->format(DateTimeInterface::RFC3339));
    }
}
