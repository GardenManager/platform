<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationAdminRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationRepository;
use GardenManager\Identity\User\Application\Query\GetUserReferenceQuery;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class GrantOrganizationAdminCommandHandler
{
    public function __construct(
        private OrganizationRepository $organizations,
        private OrganizationAdminRepository $admins,
        private QueryBus $queries,
        private ClockInterface $clock,
        private TenancyEvents $events,
        private TenancyAccess $access,
        private PermissionAudit $audit,
    ) {}

    /**
     * Adds the admin, whose user record has to exist, with the organization locked, and grants the access once the
     * transaction commits. A user who is an admin already changes no row and reports nothing, but has the access
     * written again.
     */
    public function __invoke(GrantOrganizationAdminCommand $command): void
    {
        $organization = $this->organizations->findForUpdate($command->organizationId) ?? throw OrganizationNotFound::withId($command->organizationId);
        $this->queries->ask(new GetUserReferenceQuery($command->principal, $command->userId));
        foreach ($this->admins->ofOrganizationForUpdate($command->organizationId) as $admin) {
            if ($admin->userId()->equals($command->userId)) {
                $this->access->grantAfterCommit($admin);

                return;
            }
        }

        $admin = OrganizationAdmin::granted($organization, OrganizationAdmin::newId(), $command->userId, $this->clock->now());
        $this->admins->add($admin);
        $this->events->organizationAdminGranted($admin);
        $this->audit->organizationAdminGranted($admin);
        $this->access->grantAfterCommit($admin);
    }
}
