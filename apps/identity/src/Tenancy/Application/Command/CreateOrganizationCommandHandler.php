<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationRepository;
use GardenManager\Identity\Tenancy\Domain\Policy\SignUpPolicy;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateOrganizationCommandHandler
{
    public function __construct(
        private OrganizationRepository $organizations,
        private SignUpPolicy $policy,
        private ClockInterface $clock,
    ) {}

    public function __invoke(CreateOrganizationCommand $command): void
    {
        $this->policy->assertMayCreateOrganization($command->emailVerified);
        $this->organizations->add(Organization::create($command->organizationId, trim($command->name), $this->clock->now()));
    }
}
