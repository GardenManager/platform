<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\GroupAccess;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class SyncGroupAccessCommandHandler
{
    public function __construct(
        private GroupAccess $access,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(SyncGroupAccessCommand $command): void
    {
        $repair = $this->access->syncGroup($command->tenantId, $command->groupId);
        if ($repair->changedAnything()) {
            $this->logger->info('The authorization tuples of group {group} of tenant {tenant} were repaired: {written} written and {deleted} deleted.', [
                'group' => (string) $command->groupId,
                'tenant' => (string) $command->tenantId,
                'written' => $repair->written,
                'deleted' => $repair->deleted,
            ]);
        }
    }
}
