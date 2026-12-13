<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Identity\Tenancy\Domain\Policy\SignUpPolicy;
use LogicException;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class SignUpCommandHandler
{
    public function __construct(
        private OrganizationRepository $organizations,
        private TenantRepository $tenants,
        private SignUpPolicy $policy,
        private ClockInterface $clock,
    ) {}

    public function __invoke(SignUpCommand $command): void
    {
        $principalId = PersonalPrincipal::idOf($command->principal);
        if (null !== $this->organizations->findPersonal($principalId)) {
            return;
        }
        $this->policy->assertMaySignUp($command->emailVerified);

        $now = $this->clock->now();
        $name = trim($command->name);
        if (!$this->organizations->addPersonal(Organization::personal($command->organizationId, $principalId, $name, $now))) {
            return;
        }
        $organization = $this->organizations->find($command->organizationId) ?? throw new LogicException(sprintf('Organization %s vanished after it was stored.', $command->organizationId));
        $this->tenants->add(Tenant::provisionActive($command->tenantId, $organization, $name, $now));
    }
}
