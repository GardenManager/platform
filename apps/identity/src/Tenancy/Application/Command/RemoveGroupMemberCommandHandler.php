<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\GroupMemberRemoval;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupMemberNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RemoveGroupMemberCommandHandler
{
    public function __construct(
        private GroupRepository $groups,
        private GroupMemberRemoval $removal,
        private TenancyAccess $access,
    ) {}

    public function __invoke(RemoveGroupMemberCommand $command): void
    {
        $group = $this->groups->findForUpdate($command->tenantId, $command->groupId) ?? throw GroupNotFound::withId($command->tenantId, $command->groupId);
        $member = $this->removal->remove($group, $command->userId) ?? throw GroupMemberNotFound::ofUser($command->tenantId, $command->groupId, $command->userId);
        $this->access->revokeNow($member);
    }
}
