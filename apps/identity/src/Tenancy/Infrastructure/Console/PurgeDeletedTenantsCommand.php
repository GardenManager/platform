<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Console;

use GardenManager\Identity\Tenancy\Infrastructure\Persistence\SystemDeletedTenants;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Deletes the infrastructure rows of tenants that are gone, before their own retention would.
 */
#[AsCommand(name: 'identity:tenants:purge', description: 'Delete the consumed events, recorded activities and workflow starts of tenants that were deleted.')]
final readonly class PurgeDeletedTenantsCommand
{
    public function __construct(
        private SystemDeletedTenants $tenants,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(OutputInterface $output): int
    {
        $purged = $this->tenants->purge();
        $this->logger->info('Deleted {count} infrastructure rows of deleted tenants.', ['count' => $purged]);
        $output->writeln(sprintf('Deleted %d rows of deleted tenants.', $purged));

        return Command::SUCCESS;
    }
}
