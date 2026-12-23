<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupMemberRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Takes a user out of a group in the transaction of a command that holds the lock of the group, with the event and the
 * record in the audit log. The command revokes the access of the member before the commit.
 */
final readonly class GroupMemberRemoval
{
    public function __construct(
        private GroupMemberRepository $members,
        private TenancyEvents $events,
        private PermissionAudit $audit,
        private ClockInterface $clock,
    ) {}

    /**
     * @return GroupMember|null the removed member, or null for a user who is not in the group
     */
    public function remove(Group $group, Uuid $userId): ?GroupMember
    {
        $member = $this->members->ofUser($group->tenantId(), $group->id(), $userId);
        if (null === $member) {
            return null;
        }

        $this->members->remove($member);
        $group->dismiss($this->clock->now());
        $this->events->groupMemberRemoved($member);
        $this->audit->leftGroup($member);

        return $member;
    }
}
