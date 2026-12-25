<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\DefaultRoles;
use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\ProvisionedTenant;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class FailTenantProvisioningCommandHandler
{
    public function __construct(
        private ProvisionedTenant $tenants,
        private MembershipRepository $memberships,
        private DefaultRoles $defaultRoles,
        private TenancyAccess $access,
        private PermissionAudit $audit,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    /**
     * Also removes the roles and the access that a late attempt of an earlier step wrote after they were removed; no
     * attempt of this run after this one finds the tenant provisioning.
     */
    public function __invoke(FailTenantProvisioningCommand $command): void
    {
        $tenant = $this->tenants->find($command->tenantId, $command->run);
        if (null === $tenant) {
            return;
        }
        $this->defaultRoles->removeFrom($tenant, $command->principal);
        foreach ($this->memberships->ofTenantForShare($command->tenantId) as $membership) {
            $this->memberships->remove($membership);
            $this->audit->revoked($membership);
        }
        $tenant->failProvisioning($this->clock->now());
        $this->access->removeTenantNow($tenant);
        $this->logger->error('The provisioning of tenant {tenant} failed; identity:tenant:provision starts it again.', ['tenant' => (string) $command->tenantId]);
    }
}
