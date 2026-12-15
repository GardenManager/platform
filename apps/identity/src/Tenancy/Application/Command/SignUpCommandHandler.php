<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Identity\Tenancy\Domain\Policy\SignUpPolicy;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use LogicException;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class SignUpCommandHandler
{
    public function __construct(
        private OrganizationRepository $organizations,
        private TenantRepository $tenants,
        private MembershipRepository $memberships,
        private QueryBus $queries,
        private SignUpPolicy $policy,
        private ClockInterface $clock,
        private TenancyEvents $events,
    ) {}

    /**
     * Creates the personal organization, its tenant and the owner membership of the principal, whose user record has
     * to exist, unless the principal has a personal organization.
     */
    public function __invoke(SignUpCommand $command): void
    {
        $principalId = PersonalPrincipal::idOf($command->principal);
        if (null !== $this->organizations->findPersonal($principalId)) {
            return;
        }
        $this->policy->assertMaySignUp($command->emailVerified);
        $this->queries->ask(new GetCurrentUserQuery($command->principal));

        $now = $this->clock->now();
        $name = trim($command->name);
        if (!$this->organizations->addPersonal(Organization::personal($command->organizationId, $principalId, $name, $now))) {
            return;
        }
        $organization = $this->organizations->find($command->organizationId) ?? throw new LogicException(sprintf('Organization %s vanished after it was stored.', $command->organizationId));
        $tenant = Tenant::provisionActive($command->tenantId, $organization, $name, $now);
        $owner = Membership::owner($tenant, Membership::newId(), $principalId, $now);
        $this->tenants->add($tenant);
        $this->memberships->add($owner);
        $this->events->organizationCreated($organization);
        $this->events->tenantCreated($tenant);
        $this->events->membershipCreated($owner);
    }
}
