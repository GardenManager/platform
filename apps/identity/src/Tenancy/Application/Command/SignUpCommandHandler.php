<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Application\TenantProvisioning;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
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
        private QueryBus $queries,
        private SignUpPolicy $policy,
        private ClockInterface $clock,
        private TenancyEvents $events,
        private TenancyAccess $access,
        private PermissionAudit $audit,
        private TenantProvisioning $provisioning,
    ) {}

    /**
     * Creates the personal organization with the principal, whose user record has to exist, as its admin, and its tenant,
     * whose provisioning it starts, unless the principal has a personal organization; records the admin in the audit log of
     * the cell and grants that access once the transaction commits.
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
        $tenant = Tenant::provision($command->tenantId, $organization, $name, $principalId, $now);
        $this->organizationAdmins->add($admin);
        $this->tenants->add($tenant);
        $this->events->organizationCreated($organization);
        $this->audit->organizationAdminGranted($admin);
        $this->access->grantAfterCommit($admin);
        $this->provisioning->start($tenant);
    }
}
