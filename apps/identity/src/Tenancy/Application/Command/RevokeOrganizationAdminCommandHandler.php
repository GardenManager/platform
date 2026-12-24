<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationAdminRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationRepository;
use GardenManager\Identity\Tenancy\Domain\Policy\LastAdminPolicy;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RevokeOrganizationAdminCommandHandler
{
    public function __construct(
        private OrganizationRepository $organizations,
        private OrganizationAdminRepository $admins,
        private LastAdminPolicy $lastAdmin,
        private TenancyEvents $events,
        private TenancyAccess $access,
        private PermissionAudit $audit,
    ) {}

    /**
     * Removes the admin with the organization locked, and revokes the access before the commit.
     */
    public function __invoke(RevokeOrganizationAdminCommand $command): void
    {
        $this->organizations->findForUpdate($command->organizationId) ?? throw OrganizationNotFound::withId($command->organizationId);
        $admin = $this->lastAdmin->lockForRevocation($command->organizationId, $command->userId);

        $this->admins->remove($admin);
        $this->events->organizationAdminRevoked($admin);
        $this->audit->organizationAdminRevoked($admin);
        $this->access->revokeNow($admin);
    }
}
