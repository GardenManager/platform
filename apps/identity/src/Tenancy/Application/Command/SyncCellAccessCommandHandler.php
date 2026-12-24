<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class SyncCellAccessCommandHandler
{
    public function __construct(
        private TenancyAccess $access,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(SyncCellAccessCommand $command): void
    {
        $repair = $this->access->syncCell($command->cellId);
        if ($repair->changedAnything()) {
            $this->logger->info('The authorization tuples of the cell {cell} were repaired: {written} written and {deleted} deleted.', [
                'cell' => (string) $command->cellId,
                'written' => $repair->written,
                'deleted' => $repair->deleted,
            ]);
        }
    }
}
