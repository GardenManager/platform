<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Command;

use GardenManager\Audit\AuditLog\Domain\Entity\DeletedTenant;
use GardenManager\Audit\AuditLog\Domain\Persistence\DeletedTenantRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CloseAuditLogCommandHandler
{
    public function __construct(
        private DeletedTenantRepository $tenants,
        private ClockInterface $clock,
    ) {}

    /**
     * Does nothing for a tenant whose log an earlier run of the deletion closed.
     */
    public function __invoke(CloseAuditLogCommand $command): void
    {
        if (null === $this->tenants->find($command->tenantId)) {
            $this->tenants->add(DeletedTenant::of($command->tenantId, $this->clock->now()));
        }
    }
}
