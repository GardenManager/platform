<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\ProvisionedTenant;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateTenantOwnerCommandHandler
{
    public function __construct(
        private ProvisionedTenant $tenants,
        private MembershipRepository $memberships,
        private PermissionAudit $audit,
        private ClockInterface $clock,
    ) {}

    /**
     * Records the grant in the audit log of the tenant; the event of the membership waits for the activation.
     */
    public function __invoke(CreateTenantOwnerCommand $command): void
    {
        $tenant = $this->tenants->lock($command->tenantId, $command->run);
        if (null !== $this->memberships->ofUser($command->tenantId, $tenant->founderId())) {
            return;
        }
        $owner = Membership::owner($tenant, Membership::newId(), $tenant->founderId(), $this->clock->now());
        $this->memberships->add($owner);
        $this->audit->granted($owner);
    }
}
