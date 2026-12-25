<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Application\TenantSuspension;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class SuspendTenantCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private TenantSuspension $suspension,
        private ClockInterface $clock,
    ) {}

    public function __invoke(SuspendTenantCommand $command): void
    {
        $userId = PersonalPrincipal::idOf($command->principal);
        $tenant = $this->tenants->findForUpdate($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        $now = $this->clock->now();
        if (TenantStatus::Suspended !== $tenant->status()) {
            $tenant->suspend($now);
        } elseif (!$tenant->takeOverRun($now)) {
            return;
        }
        $this->suspension->suspend($tenant, $userId);
    }
}
