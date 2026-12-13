<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateTenantCommandHandler
{
    public function __construct(
        private OrganizationRepository $organizations,
        private TenantRepository $tenants,
        private ClockInterface $clock,
    ) {}

    public function __invoke(CreateTenantCommand $command): void
    {
        $organization = $this->organizations->find($command->organizationId) ?? throw OrganizationNotFound::withId($command->organizationId);
        $this->tenants->add(Tenant::provisionActive($command->tenantId, $organization, trim($command->name), $this->clock->now()));
    }
}
