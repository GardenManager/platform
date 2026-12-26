<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Console;

use GardenManager\Audit\AuditLog\Infrastructure\Persistence\SystemDeletedTenants;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Forgets the deleted tenants whose last entry went with its month, so that nothing names them any more.
 */
#[AsCommand(name: 'audit:deleted-tenants:purge', description: 'Forget the deleted tenants whose audit log the retention dropped.')]
final readonly class PurgeDeletedTenantsCommand
{
    public function __construct(
        private SystemDeletedTenants $tenants,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(OutputInterface $output): int
    {
        $forgotten = $this->tenants->forgetWithoutEntries();
        $this->logger->info('Forgot {count} deleted tenants without an audit entry.', ['count' => $forgotten]);
        $output->writeln(sprintf('Forgot %d deleted tenants without an audit entry.', $forgotten));

        return Command::SUCCESS;
    }
}
