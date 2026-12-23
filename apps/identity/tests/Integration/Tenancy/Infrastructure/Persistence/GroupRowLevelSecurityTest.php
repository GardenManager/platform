<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupMemberRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\DoctrineGroupMemberRepository;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\DoctrineGroupRepository;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\DoctrineMembershipRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The policies of the tables tenant_group and group_member and their foreign keys, as the app role meets them in
 * identity_test, and the repositories over them.
 */
#[CoversClass(DoctrineGroupRepository::class)]
#[CoversClass(DoctrineGroupMemberRepository::class)]
#[CoversClass(DoctrineMembershipRepository::class)]
final class GroupRowLevelSecurityTest extends KernelTestCase
{
    private Ulid $tenantA;
    private Ulid $tenantB;
    private Ulid $prunersA;
    private Ulid $waterersA;
    private Ulid $prunersB;
    private Uuid $sam;
    private Uuid $kim;
    private Uuid $lee;

    protected function setUp(): void
    {
        [$this->sam, $this->kim, $this->lee] = [Uuid::v4(), Uuid::v4(), Uuid::v4()];
        $this->tenantA = StoredTenants::create(self::getContainer());
        $this->tenantB = StoredTenants::create(self::getContainer());
        StoredTenants::addMember(self::getContainer(), $this->tenantA, $this->sam);
        StoredTenants::addMember(self::getContainer(), $this->tenantA, $this->kim);
        StoredTenants::addMember(self::getContainer(), $this->tenantB, $this->lee);
        $this->prunersA = StoredTenants::addGroup(self::getContainer(), $this->tenantA, 'Pruners', $this->sam, $this->kim);
        $this->waterersA = StoredTenants::addGroup(self::getContainer(), $this->tenantA, 'Waterers', $this->kim);
        $this->prunersB = StoredTenants::addGroup(self::getContainer(), $this->tenantB, 'Pruners', $this->lee);
    }

    public function testInsideATenantOnlyItsGroupsAndTheirMembersAreVisibleAndOutsideNone(): void
    {
        self::assertSame([$this->prunersA->toRfc4122(), $this->waterersA->toRfc4122()], $this->visible($this->tenantA, 'tenant_group', 'id'));
        self::assertSame([$this->prunersA->toRfc4122(), $this->prunersA->toRfc4122(), $this->waterersA->toRfc4122()], $this->visible($this->tenantA, 'group_member', 'group_id'));
        self::assertSame([$this->prunersB->toRfc4122()], $this->visible($this->tenantB, 'group_member', 'group_id'));
        self::assertSame([[], []], [$this->visible(null, 'tenant_group', 'id'), $this->visible(null, 'group_member', 'group_id')]);
    }

    public function testARowOfAnotherTenantIsNeitherChangedDeletedNorInserted(): void
    {
        $group = ['id' => $this->prunersB->toRfc4122()];
        $member = ['group_id' => $this->prunersB->toRfc4122()];
        $lee = $this->membershipOf($this->tenantB, $this->lee);

        foreach ([$this->tenantA, null] as $tenant) {
            self::assertSame(0, $this->inTenant($tenant, fn(): int|string => $this->connection()->update('tenant_group', ['name' => 'Taken over'], $group)));
            self::assertSame(0, $this->inTenant($tenant, fn(): int|string => $this->connection()->delete('group_member', $member)));
            self::assertSame(0, $this->inTenant($tenant, fn(): int|string => $this->connection()->delete('tenant_group', $group)));
            self::assertSame('42501', $this->sqlStateOf(fn(): int|string => $this->inTenant($tenant, fn(): int|string => $this->insertGroup($this->tenantB, 'Intruders'))));
            self::assertSame('42501', $this->sqlStateOf(fn(): int|string => $this->inTenant($tenant, fn(): int|string => $this->insertMember($this->tenantB, $this->prunersB, $lee))));
        }
    }

    public function testAGroupTakesInAMembershipOfItsOwnTenantOnly(): void
    {
        $lee = $this->membershipOf($this->tenantB, $this->lee);
        $sam = $this->membershipOf($this->tenantA, $this->sam);

        self::assertSame('23503', $this->sqlStateOf(fn(): int|string => $this->inTenant($this->tenantA, fn(): int|string => $this->insertMember($this->tenantA, $this->prunersA, $lee))));
        self::assertSame('23503', $this->sqlStateOf(fn(): int|string => $this->inTenant($this->tenantA, fn(): int|string => $this->insertMember($this->tenantA, $this->prunersB, $sam))));
        self::assertSame(1, $this->inTenant($this->tenantA, fn(): int|string => $this->insertMember($this->tenantA, $this->waterersA, $sam)));
    }

    public function testATenantHasEachNameOnceAGroupEachMemberOnceAndAMembershipInAGroupStays(): void
    {
        $sam = $this->membershipOf($this->tenantA, $this->sam);

        self::assertSame('23505', $this->sqlStateOf(fn(): int|string => $this->inTenant($this->tenantA, fn(): int|string => $this->insertGroup($this->tenantA, 'Pruners'))));
        self::assertSame('23505', $this->sqlStateOf(fn(): int|string => $this->inTenant($this->tenantA, fn(): int|string => $this->insertMember($this->tenantA, $this->prunersA, $sam))));
        self::assertSame('23503', $this->sqlStateOf(fn(): int|string => $this->inTenant($this->tenantA, fn(): int|string => $this->connection()->delete('membership', ['id' => $sam->toRfc4122()]))));
    }

    public function testTheRepositoriesFindTheGroupsAndMembersOfTheirTenantOnly(): void
    {
        $groups = self::getContainer()->get(GroupRepository::class);
        $members = self::getContainer()->get(GroupMemberRepository::class);
        $memberships = self::getContainer()->get(MembershipRepository::class);
        self::assertInstanceOf(GroupRepository::class, $groups);
        self::assertInstanceOf(GroupMemberRepository::class, $members);
        self::assertInstanceOf(MembershipRepository::class, $memberships);
        [$pruners, $waterers] = [(string) $this->prunersA, (string) $this->waterersA];
        [$sam, $kim] = [$this->sam->toRfc4122(), $this->kim->toRfc4122()];
        $ids = static fn(array $page): array => array_map(static fn(mixed $group): ?string => $group instanceof Group ? (string) $group->id() : null, $page);
        $users = static fn(array $page): array => array_map(static fn(mixed $row): ?string => $row instanceof GroupMember || $row instanceof Membership ? $row->userId()->toRfc4122() : null, $page);

        $groupsFound = $this->inTenant($this->tenantA, fn(): array => [
            [$groups->find($this->tenantA, $this->prunersA), $groups->find($this->tenantA, $this->prunersB), $groups->findNamed($this->tenantA, 'Pruners'), $groups->findNamed($this->tenantA, 'pruners'), $groups->findForUpdate($this->tenantA, $this->waterersA), $groups->findForShare($this->tenantA, $this->prunersA)],
            $groups->ofTenantAfter($this->tenantA, null, 5),
            $groups->ofTenantAfter($this->tenantA, $this->prunersA, 5),
            $groups->ofTenantBefore($this->tenantA, Group::newId(), 5),
            $groups->ofTenantBefore($this->tenantA, Group::newId(), 1),
            $groups->ofUserForUpdate($this->tenantA, $this->kim),
            $groups->ofUserForUpdate($this->tenantA, $this->sam),
            $groups->ofUserForUpdate($this->tenantB, $this->lee),
        ]);
        self::assertSame([[$pruners, null, $pruners, null, $waterers, $pruners], [$pruners, $waterers], [$waterers], [$waterers, $pruners], [$waterers], [$pruners, $waterers], [$pruners], []], array_map($ids, $groupsFound));

        $membersFound = $this->inTenant($this->tenantA, function () use ($members): array {
            $all = $members->ofGroup($this->tenantA, $this->prunersA);
            self::assertCount(2, $all);

            return [
                [$members->ofUser($this->tenantA, $this->prunersA, $this->sam), $members->ofUser($this->tenantA, $this->waterersA, $this->sam), $members->ofUser($this->tenantB, $this->prunersB, $this->lee)],
                $all,
                $members->ofGroupAfter($this->tenantA, $this->prunersA, null, 1),
                $members->ofGroupAfter($this->tenantA, $this->prunersA, $all[0]->id(), 5),
                $members->ofGroupBefore($this->tenantA, $this->prunersA, GroupMember::newId(), 5),
                $members->ofGroupBefore($this->tenantA, $this->prunersA, GroupMember::newId(), 1),
                $members->ofGroup($this->tenantB, $this->prunersB),
            ];
        });
        self::assertSame([[$sam, null, null], [$sam, $kim], [$sam], [$kim], [$kim, $sam], [$kim], []], array_map($users, $membersFound));

        $membershipsFound = $this->inTenant($this->tenantA, fn(): array => [
            $memberships->ofTenantAfter($this->tenantA, null, 5),
            $memberships->ofTenantAfter($this->tenantA, $memberships->ofUserForShare($this->tenantA, $this->sam)?->id(), 5),
            $memberships->ofTenantBefore($this->tenantA, Membership::newId(), 5),
            $memberships->ofTenantAfter($this->tenantA, null, 5, $this->waterersA),
            $memberships->ofTenantAfter($this->tenantA, null, 5, $this->prunersA),
            $memberships->ofTenantBefore($this->tenantA, Membership::newId(), 5, $this->waterersA),
            $memberships->ofTenantAfter($this->tenantB, null, 5),
        ]);
        self::assertSame([[$sam, $kim], [$kim], [$kim, $sam], [$sam], [], [$sam], []], array_map($users, $membershipsFound));
    }

    private function insertGroup(Ulid $tenantId, string $name): int|string
    {
        return $this->connection()->insert('tenant_group', [
            'tenant_id' => $tenantId->toRfc4122(),
            'id' => Group::newId()->toRfc4122(),
            'name' => $name,
            'description' => '',
            'member_count' => 0,
            'version' => 1,
            'created_at' => '2026-12-23 09:00:00+00',
            'updated_at' => '2026-12-23 09:00:00+00',
        ]);
    }

    private function insertMember(Ulid $tenantId, Ulid $groupId, Ulid $membershipId): int|string
    {
        return $this->connection()->insert('group_member', [
            'tenant_id' => $tenantId->toRfc4122(),
            'id' => GroupMember::newId()->toRfc4122(),
            'group_id' => $groupId->toRfc4122(),
            'membership_id' => $membershipId->toRfc4122(),
            'created_at' => '2026-12-23 09:00:00+00',
        ]);
    }

    private function membershipOf(Ulid $tenantId, Uuid $userId): Ulid
    {
        $memberships = self::getContainer()->get(MembershipRepository::class);
        self::assertInstanceOf(MembershipRepository::class, $memberships);
        $membership = $this->inTenant($tenantId, static fn(): ?Membership => $memberships->ofUser($tenantId, $userId));
        self::assertNotNull($membership);

        return $membership->id();
    }

    /**
     * @return list<string> the values of the column in the visible rows, in the order of their ids
     */
    private function visible(?Ulid $tenantId, string $table, string $column): array
    {
        /** @var list<string> */
        return $this->inTenant($tenantId, fn(): array => $this->connection()->createQueryBuilder()->select($column)->from($table)->orderBy('id')->fetchFirstColumn());
    }

    /**
     * @param callable(): mixed $work
     */
    private function sqlStateOf(callable $work): ?string
    {
        try {
            $work();
        } catch (DriverException $failure) {
            return $failure->getSQLState();
        }

        return null;
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function inTenant(?Ulid $tenantId, callable $work): mixed
    {
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        $context->reset();
        if (null !== $tenantId) {
            $context->enter($tenantId);
        }
        try {
            return $transaction->run($work);
        } finally {
            $context->reset();
        }
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
