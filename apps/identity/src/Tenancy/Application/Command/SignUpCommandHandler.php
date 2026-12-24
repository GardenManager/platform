<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\DefaultRoles;
use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationAdminRepository;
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
        private OrganizationAdminRepository $organizationAdmins,
        private TenantRepository $tenants,
        private MembershipRepository $memberships,
        private QueryBus $queries,
        private SignUpPolicy $policy,
        private ClockInterface $clock,
        private TenancyEvents $events,
        private TenancyAccess $access,
        private PermissionAudit $audit,
        private DefaultRoles $defaultRoles,
    ) {}

    /**
     * Creates the personal organization with the principal as its admin, its tenant with the default roles and the owner
     * membership of the principal, whose user record has to exist, unless the principal has a personal organization;
     * records what the membership and the roles grant in the audit log of the tenant, and the admin in that of the cell, and grants that access once the
     * transaction commits.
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
        $admin = OrganizationAdmin::first($organization, OrganizationAdmin::newId(), $principalId, $now);
        $tenant = Tenant::provisionActive($command->tenantId, $organization, $name, $now);
        $owner = Membership::owner($tenant, Membership::newId(), $principalId, $now);
        $this->organizationAdmins->add($admin);
        $this->tenants->add($tenant);
        $this->memberships->add($owner);
        $this->events->organizationCreated($organization);
        $this->events->tenantCreated($tenant);
        $this->events->membershipCreated($owner);
        $this->audit->organizationAdminGranted($admin);
        $this->audit->granted($owner);
        $this->access->grantAfterCommit($admin, $tenant, $owner, ...$this->defaultRoles->createIn($tenant, $now));
    }
}
