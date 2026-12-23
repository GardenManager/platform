<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNameTaken;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Api\Exception\VersionStale;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ChangeGroupCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private GroupRepository $groups,
        private ClockInterface $clock,
        private TenancyEvents $events,
    ) {}

    /**
     * Changes the group with the tenant and then the group locked. A change to what the group is already reports
     * nothing.
     */
    public function __invoke(ChangeGroupCommand $command): void
    {
        $this->tenants->findForUpdate($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        $group = $this->groups->findForUpdate($command->tenantId, $command->groupId) ?? throw GroupNotFound::withId($command->tenantId, $command->groupId);
        VersionStale::unlessCurrent($command->expectedVersion, $group->revision());
        $name = null === $command->name ? null : trim($command->name);
        $named = null === $name ? null : $this->groups->findNamed($command->tenantId, $name);
        if (null !== $name && null !== $named && !$named->id()->equals($group->id())) {
            throw GroupNameTaken::of($command->tenantId, $name);
        }

        if ($group->change($name, null === $command->description ? null : trim($command->description), $this->clock->now())) {
            $this->events->groupChanged($group);
        }
    }
}
