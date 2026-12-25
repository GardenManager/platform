<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Application\TenantProvisioning;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateTenantCommandHandler
{
    public function __construct(
        private OrganizationRepository $organizations,
        private TenantRepository $tenants,
        private QueryBus $queries,
        private ClockInterface $clock,
        private TenantProvisioning $provisioning,
    ) {}

    /**
     * Stores the tenant and starts its provisioning, which makes the principal, whose user record has to exist, its owner.
     */
    public function __invoke(CreateTenantCommand $command): void
    {
        $organization = $this->organizations->find($command->organizationId) ?? throw OrganizationNotFound::withId($command->organizationId);
        $this->queries->ask(new GetCurrentUserQuery($command->principal));

        $tenant = Tenant::provision($command->tenantId, $organization, trim($command->name), PersonalPrincipal::idOf($command->principal), $this->clock->now());
        $this->tenants->add($tenant);
        $this->provisioning->start($tenant);
    }
}
