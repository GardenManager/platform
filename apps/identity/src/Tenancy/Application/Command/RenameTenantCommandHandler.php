<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Api\Exception\VersionStale;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RenameTenantCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private ClockInterface $clock,
    ) {}

    public function __invoke(RenameTenantCommand $command): void
    {
        $tenant = $this->tenants->findForUpdate($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        VersionStale::unlessCurrent($command->expectedVersion, $tenant->revision());
        $tenant->rename(trim($command->name), $this->clock->now());
    }
}
