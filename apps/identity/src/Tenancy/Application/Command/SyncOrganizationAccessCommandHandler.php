<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class SyncOrganizationAccessCommandHandler
{
    public function __construct(
        private TenancyAccess $access,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(SyncOrganizationAccessCommand $command): void
    {
        $repair = $this->access->syncOrganization($command->organizationId);
        if ($repair->changedAnything()) {
            $this->logger->info('The authorization tuples of organization {organization} were repaired: {written} written and {deleted} deleted.', [
                'organization' => (string) $command->organizationId,
                'written' => $repair->written,
                'deleted' => $repair->deleted,
            ]);
        }
    }
}
