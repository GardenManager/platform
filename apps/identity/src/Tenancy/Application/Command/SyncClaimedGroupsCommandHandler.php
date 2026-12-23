<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\GroupMemberRemoval;
use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Enum\GroupMemberOrigin;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupFull;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupMemberRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Ulid;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class SyncClaimedGroupsCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private MembershipRepository $memberships,
        private GroupRepository $groups,
        private GroupMemberRepository $members,
        private GroupMemberRemoval $removal,
        private ClockInterface $clock,
        private TenancyEvents $events,
        private TenancyAccess $access,
        private PermissionAudit $audit,
        private LoggerInterface $logger,
    ) {}

    /**
     * Reads what changes without a lock. A change locks the tenant, the membership and then the groups in the order of
     * their ids, as every command that locks two of them, and decides again under the locks. The tuples of the members who
     * stay are written again too.
     */
    public function __invoke(SyncClaimedGroupsCommand $command): void
    {
        $members = $this->members->ofUserInTenant($command->tenantId, $command->userId);
        $claimed = self::byId($command->groupIds);
        $granted = array_values(array_filter($members, static fn(GroupMember $member): bool => GroupMemberOrigin::Claim === $member->origin() && array_key_exists((string) $member->group()->id(), $claimed)));
        $changes = self::changes($claimed, $members);
        if ([] !== $changes) {
            array_push($granted, ...$this->follow($command, $claimed, $changes));
        }
        if ([] !== $granted) {
            usort($granted, static fn(GroupMember $a, GroupMember $b): int => (string) $a->group()->id() <=> (string) $b->group()->id());
            $this->access->grantAfterCommit(...$granted);
        }
    }

    /**
     * @param array<string, Ulid> $claimed by id
     * @param array<string, Ulid> $changes by id
     *
     * @return list<GroupMember> the user in the groups they joined
     */
    private function follow(SyncClaimedGroupsCommand $command, array $claimed, array $changes): array
    {
        $tenant = $this->tenants->findForShare($command->tenantId);
        if (TenantStatus::Active !== $tenant?->status()) {
            $this->logger->info('The groups of {user} in the tenant {tenant} do not follow the group claim, because the tenant is not active.', self::context($command));

            return [];
        }
        $membership = $this->memberships->ofUserForShare($command->tenantId, $command->userId);
        if (null === $membership) {
            return [];
        }
        ksort($changes, SORT_STRING);
        $locked = [];
        foreach ($changes as $id => $groupId) {
            $group = $this->groups->findForUpdate($command->tenantId, $groupId);
            if (null === $group) {
                $this->logger->warning('The group claim maps to the group {group} of the tenant {tenant}, which does not exist.', ['group' => $id] + self::context($command));
                continue;
            }
            $locked[$id] = $group;
        }

        $changes = self::changes($claimed, $this->members->ofUserInTenant($command->tenantId, $command->userId));

        return $this->apply($command, $claimed, $membership, array_intersect_key($locked, $changes));
    }

    /**
     * @param array<string, Ulid>  $claimed by id
     * @param array<string, Group> $groups  those to join or to leave, locked
     *
     * @return list<GroupMember> the user in the groups they joined
     */
    private function apply(SyncClaimedGroupsCommand $command, array $claimed, Membership $membership, array $groups): array
    {
        $left = [];
        $joined = [];
        foreach ($groups as $id => $group) {
            if (!array_key_exists($id, $claimed)) {
                $left[] = $this->removal->remove($group, $command->userId);
                continue;
            }
            try {
                $member = $group->admit(GroupMember::newId(), $membership, GroupMemberOrigin::Claim, $this->clock->now());
            } catch (GroupFull) {
                $this->logger->warning('The group claim maps to the group {group} of the tenant {tenant}, which takes in no more members.', ['group' => $id] + self::context($command));
                continue;
            }
            $this->members->add($member);
            $this->events->groupMemberAdded($member);
            $this->audit->joinedGroup($member);
            $joined[] = $member;
        }
        $left = array_values(array_filter($left));
        if ([] !== $left) {
            $this->access->revokeNow(...$left);
        }

        return $joined;
    }

    /**
     * The claimed groups that the user is not in, and those that only an earlier claim put the user into.
     *
     * @param array<string, Ulid> $claimed by id
     * @param list<GroupMember>   $members the user in each of their groups
     *
     * @return array<string, Ulid> by id
     */
    private static function changes(array $claimed, array $members): array
    {
        $changes = $claimed;
        foreach ($members as $member) {
            $groupId = $member->group()->id();
            if (array_key_exists((string) $groupId, $changes)) {
                unset($changes[(string) $groupId]);
            } elseif (GroupMemberOrigin::Claim === $member->origin()) {
                $changes[(string) $groupId] = $groupId;
            }
        }

        return $changes;
    }

    /**
     * @param list<Ulid> $groupIds
     *
     * @return array<string, Ulid>
     */
    private static function byId(array $groupIds): array
    {
        $byId = [];
        foreach ($groupIds as $groupId) {
            $byId[(string) $groupId] = $groupId;
        }

        return $byId;
    }

    /**
     * @return array{user: string, tenant: string}
     */
    private static function context(SyncClaimedGroupsCommand $command): array
    {
        return ['user' => $command->userId->toRfc4122(), 'tenant' => (string) $command->tenantId];
    }
}
