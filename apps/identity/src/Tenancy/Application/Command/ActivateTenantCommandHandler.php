<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantNotProvisioning;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use LogicException;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ActivateTenantCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private MembershipRepository $memberships,
        private RoleRepository $roles,
        private TenancyEvents $events,
        private ClockInterface $clock,
    ) {}

    /**
     * Does nothing for a tenant that an earlier attempt activated. A tenant without its owner or a default role, whose
     * provisioning is being undone, stays as it is.
     */
    public function __invoke(ActivateTenantCommand $command): void
    {
        $tenant = $this->tenants->findForUpdate($command->tenantId);
        if (TenantStatus::Active === $tenant?->status() && $tenant->isProvisionedBy($command->run)) {
            return;
        }
        if (TenantStatus::Provisioning !== $tenant?->status() || !$tenant->isProvisionedBy($command->run)) {
            throw TenantNotProvisioning::withId($command->tenantId);
        }
        $memberships = $this->memberships->ofTenantForShare($command->tenantId);
        $roles = $this->roles->ofTenantForShare($command->tenantId);
        if ([] === $memberships || count(DefaultRole::cases()) !== count(array_filter($roles, static fn(Role $role): bool => null !== $role->defaultRole()))) {
            throw new LogicException(sprintf('Tenant %s has not got its owner and its default roles.', $command->tenantId));
        }

        $tenant->activate($this->clock->now());
        $this->events->tenantCreated($tenant);
        array_map($this->events->membershipCreated(...), $memberships);
        array_map($this->events->roleCreated(...), $roles);
    }
}
