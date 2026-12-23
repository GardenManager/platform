<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNameTaken;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateGroupCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private GroupRepository $groups,
        private ClockInterface $clock,
        private TenancyEvents $events,
        private TenancyAccess $access,
    ) {}

    /**
     * Adds the group with the tenant locked, so that no other group takes its name meanwhile.
     */
    public function __invoke(CreateGroupCommand $command): void
    {
        $tenant = $this->tenants->findForUpdate($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        $name = trim($command->name);
        if (null !== $this->groups->findNamed($command->tenantId, $name)) {
            throw GroupNameTaken::of($command->tenantId, $name);
        }

        $group = Group::create($tenant, $command->groupId, $name, trim($command->description), $this->clock->now());
        $this->groups->add($group);
        $this->events->groupCreated($group);
        $this->access->grantAfterCommit($group);
    }
}
