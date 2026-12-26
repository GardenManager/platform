<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Application\TenantAnswers;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationAdminRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RemovePersonalOrganizationCommandHandler
{
    public function __construct(
        private OrganizationRepository $organizations,
        private OrganizationAdminRepository $admins,
        private TenantAnswers $answers,
        private TenancyEvents $events,
        private PermissionAudit $audit,
        private TenancyAccess $access,
    ) {}

    /**
     * Removes its admins too, with their access before the commit.
     */
    public function __invoke(RemovePersonalOrganizationCommand $command): void
    {
        $this->answers->forgetCreationOf($command->tenantId);
        $organization = $this->organizations->findForUpdate($command->organizationId);
        if (null === $organization?->personalPrincipalId()) {
            return;
        }
        $admins = $this->admins->ofOrganizationForUpdate($command->organizationId);
        if (!$this->organizations->removeWithoutTenants($organization)) {
            return;
        }
        array_map($this->audit->organizationAdminRevoked(...), $admins);
        $this->events->organizationDeleted($organization);
        $this->access->revokeNow(...$admins);
    }
}
