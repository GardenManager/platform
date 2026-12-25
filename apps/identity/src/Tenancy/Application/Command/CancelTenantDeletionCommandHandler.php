<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Application\TenantInRun;
use GardenManager\Identity\Tenancy\Application\TenantSuspension;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantNotInRun;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CancelTenantDeletionCommandHandler
{
    public function __construct(
        private TenantInRun $tenants,
        private TenancyAccess $access,
        private TenantSuspension $suspension,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    /**
     * @throws TenantNotInRun also once the deletion passed the point of no return
     */
    public function __invoke(CancelTenantDeletionCommand $command): void
    {
        $tenant = $this->tenants->lock($command->tenantId, $command->run, TenantStatus::Deleting);
        if (!$tenant->cancelDeletion($this->clock->now())) {
            throw TenantNotInRun::of($command->tenantId, $command->run);
        }
        if (null === $tenant->runEndedAt()) {
            // The deletion replaced a run at work, which begins again and changes the access itself.
            TenantStatus::Suspended === $tenant->status() ? $this->suspension->suspend($tenant, $command->userId) : $this->suspension->resume($tenant, $command->userId);
        } elseif ($tenant->status()->grantsAccess()) {
            $this->access->grantTenantNow($tenant);
        } else {
            $this->access->removeTenantNow($tenant);
        }
        $this->logger->error('The deletion of tenant {tenant} failed before anything was removed; the tenant is {status} again.', [
            'tenant' => (string) $command->tenantId,
            'status' => $tenant->status()->value,
        ]);
    }
}
