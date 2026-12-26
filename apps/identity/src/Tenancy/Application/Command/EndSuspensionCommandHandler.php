<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Application\TenantInRun;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantNotInRun;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class EndSuspensionCommandHandler
{
    public function __construct(
        private TenantInRun $tenants,
        private TenancyEvents $events,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws TenantNotInRun
     */
    public function __invoke(EndSuspensionCommand $command): void
    {
        $tenant = $this->tenants->lock($command->tenantId, $command->run, TenantStatus::Suspended);
        $tenant->endRun($this->clock->now());
        $this->events->tenantSuspended($tenant);
    }
}
