<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantNameNotConfirmed;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Starts the deletion of a tenant, whose row the command holds locked, once the name confirms it.
 */
final readonly class TenantDeletionRequest
{
    public function __construct(
        private TenantDeletion $deletion,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws TenantNameNotConfirmed
     */
    public function start(Tenant $tenant, string $name, Uuid $userId): void
    {
        if (trim($name) !== $tenant->name()) {
            throw TenantNameNotConfirmed::of($tenant->tenantId());
        }
        $tenant->delete($this->clock->now());
        $this->deletion->start($tenant, $userId);
    }
}
