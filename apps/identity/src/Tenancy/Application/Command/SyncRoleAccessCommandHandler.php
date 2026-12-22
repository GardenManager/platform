<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\RoleAccess;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class SyncRoleAccessCommandHandler
{
    public function __construct(
        private RoleAccess $access,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(SyncRoleAccessCommand $command): void
    {
        $repair = $this->access->syncRole($command->tenantId, $command->roleId);
        if ($repair->changedAnything()) {
            $this->logger->info('The authorization tuples of role {role} of tenant {tenant} were repaired: {written} written and {deleted} deleted.', [
                'role' => (string) $command->roleId,
                'tenant' => (string) $command->tenantId,
                'written' => $repair->written,
                'deleted' => $repair->deleted,
            ]);
        }
    }
}
