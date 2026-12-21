<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class SyncTenantAccessCommandHandler
{
    public function __construct(
        private TenancyAccess $access,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(SyncTenantAccessCommand $command): void
    {
        $repair = $this->access->syncTenant($command->tenantId);
        if ($repair->changedAnything()) {
            $this->logger->info('The authorization tuples of tenant {tenant} were repaired: {written} written and {deleted} deleted.', [
                'tenant' => (string) $command->tenantId,
                'written' => $repair->written,
                'deleted' => $repair->deleted,
            ]);
        }
    }
}
