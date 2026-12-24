<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Application\TenantSwitchAudit;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RecordTenantSwitchCommandHandler
{
    public function __construct(
        private TenantSwitchAudit $audit,
    ) {}

    public function __invoke(RecordTenantSwitchCommand $command): void
    {
        $this->audit->entered($command->tenantId, PersonalPrincipal::idOf($command->principal));
    }
}
