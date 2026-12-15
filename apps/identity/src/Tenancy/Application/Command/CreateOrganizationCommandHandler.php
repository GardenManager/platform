<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Persistence\CellBootstrapRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationRepository;
use GardenManager\Identity\Tenancy\Domain\Policy\SignUpPolicy;
use GardenManager\Platform\Cqrs\Authorization\PrincipalType;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateOrganizationCommandHandler
{
    public function __construct(
        private OrganizationRepository $organizations,
        private SignUpPolicy $policy,
        private ClockInterface $clock,
        private CellBootstrapRepository $cells,
        private TenancyEvents $events,
    ) {}

    public function __invoke(CreateOrganizationCommand $command): void
    {
        $operator = PrincipalType::User === $command->principal->type && $this->cells->isOperator(Uuid::fromString($command->principal->id));
        $this->policy->assertMayCreateOrganization($command->emailVerified, $operator);
        $organization = Organization::create($command->organizationId, trim($command->name), $this->clock->now());
        $this->organizations->add($organization);
        $this->events->organizationCreated($organization);
    }
}
