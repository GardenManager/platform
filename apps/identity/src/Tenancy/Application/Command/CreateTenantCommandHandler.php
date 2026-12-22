<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\DefaultRoles;
use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateTenantCommandHandler
{
    public function __construct(
        private OrganizationRepository $organizations,
        private TenantRepository $tenants,
        private MembershipRepository $memberships,
        private QueryBus $queries,
        private ClockInterface $clock,
        private TenancyEvents $events,
        private TenancyAccess $access,
        private PermissionAudit $audit,
        private DefaultRoles $defaultRoles,
    ) {}

    /**
     * Creates the tenant with the owner membership of the principal, whose user record has to exist, and the default
     * roles, records what they grant in the audit log of the tenant and grants it once the transaction commits.
     */
    public function __invoke(CreateTenantCommand $command): void
    {
        $organization = $this->organizations->find($command->organizationId) ?? throw OrganizationNotFound::withId($command->organizationId);
        $this->queries->ask(new GetCurrentUserQuery($command->principal));

        $now = $this->clock->now();
        $tenant = Tenant::provisionActive($command->tenantId, $organization, trim($command->name), $now);
        $owner = Membership::owner($tenant, Membership::newId(), PersonalPrincipal::idOf($command->principal), $now);
        $this->tenants->add($tenant);
        $this->memberships->add($owner);
        $this->events->tenantCreated($tenant);
        $this->events->membershipCreated($owner);
        $this->audit->granted($owner);
        $this->access->grantAfterCommit($tenant, $owner, ...$this->defaultRoles->createIn($tenant, $now));
    }
}
