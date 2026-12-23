<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Enum\GroupMemberOrigin;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupMemberRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class AddGroupMemberCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private MembershipRepository $memberships,
        private GroupRepository $groups,
        private GroupMemberRepository $members,
        private ClockInterface $clock,
        private TenancyEvents $events,
        private TenancyAccess $access,
        private PermissionAudit $audit,
    ) {}

    /**
     * Adds the member with the tenant, the membership and then the group locked, the order of every command that locks
     * two of them. A user whom a claim put into the group stays in it as one added by hand, which the audit log records
     * as another grant; for any other user who is in the group already it only writes the tuple again.
     */
    public function __invoke(AddGroupMemberCommand $command): void
    {
        $this->tenants->findForShare($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        $membership = $this->memberships->ofUserForShare($command->tenantId, $command->userId);
        $group = $this->groups->findForUpdate($command->tenantId, $command->groupId) ?? throw GroupNotFound::withId($command->tenantId, $command->groupId);
        if (null === $membership) {
            throw MembershipNotFound::ofUser($command->tenantId, $command->userId);
        }

        $member = $this->members->ofUser($command->tenantId, $command->groupId, $command->userId);
        if (null === $member) {
            $member = $group->admit(GroupMember::newId(), $membership, GroupMemberOrigin::Manual, $this->clock->now());
            $this->members->add($member);
            $this->events->groupMemberAdded($member);
            $this->audit->joinedGroup($member);
        } elseif ($member->keepByHand()) {
            $this->audit->joinedGroup($member);
        }
        $this->access->grantAfterCommit($member);
    }
}
