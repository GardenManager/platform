<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Persistence\CellBootstrapRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationAdminRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationRepository;
use GardenManager\Identity\Tenancy\Domain\Policy\SignUpPolicy;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Platform\Cqrs\Authorization\PrincipalType;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateOrganizationCommandHandler
{
    public function __construct(
        private OrganizationRepository $organizations,
        private OrganizationAdminRepository $organizationAdmins,
        private SignUpPolicy $policy,
        private CellBootstrapRepository $cells,
        private QueryBus $queries,
        private TenancyEvents $events,
        private TenancyAccess $access,
        private PermissionAudit $audit,
    ) {}

    /**
     * Creates the organization with the principal, whose user record has to exist, as its first admin, and grants that
     * once the transaction commits.
     */
    public function __invoke(CreateOrganizationCommand $command): void
    {
        $operator = PrincipalType::User === $command->principal->type && $this->cells->isOperator(Uuid::fromString($command->principal->id));
        $this->policy->assertMayCreateOrganization($command->emailVerified, $operator);
        $this->queries->ask(new GetCurrentUserQuery($command->principal));
        $organization = Organization::create($command->organizationId, trim($command->name), $command->createdAt);
        $admin = OrganizationAdmin::first($organization, OrganizationAdmin::newId(), PersonalPrincipal::idOf($command->principal), $command->createdAt);
        $this->organizations->add($organization);
        $this->organizationAdmins->add($admin);
        $this->events->organizationCreated($organization);
        $this->audit->organizationAdminGranted($admin);
        $this->access->grantAfterCommit($admin);
    }
}
