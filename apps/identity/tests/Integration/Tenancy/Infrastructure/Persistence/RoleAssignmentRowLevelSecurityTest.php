<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use GardenManager\Identity\Tenancy\Domain\ValueObject\RoleAssignees;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\DoctrineRoleAssignmentRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The policy of the table role_assignment, its foreign keys and checks, as the app role meets them in identity_test, and
 * the repository over it.
 */
#[CoversClass(DoctrineRoleAssignmentRepository::class)]
final class RoleAssignmentRowLevelSecurityTest extends KernelTestCase
{
    private Ulid $tenantA;
    private Ulid $tenantB;
    private Ulid $roleA;
    private Ulid $roleB;
    private Ulid $groupA;
    private Ulid $groupB;
    private Uuid $sam;
    private Uuid $kim;
    private Uuid $lee;
    private Ulid $toSam;
    private Ulid $toGroup;
    private Ulid $toLee;

    protected function setUp(): void
    {
        [$this->sam, $this->kim, $this->lee] = [Uuid::v4(), Uuid::v4(), Uuid::v4()];
        $container = self::getContainer();
        $this->tenantA = StoredTenants::create($container);
        $this->tenantB = StoredTenants::create($container);
        StoredTenants::addMember($container, $this->tenantA, $this->sam);
        StoredTenants::addMember($container, $this->tenantA, $this->kim);
        StoredTenants::addMember($container, $this->tenantB, $this->lee);
        $this->groupA = StoredTenants::addGroup($container, $this->tenantA, 'Pruners', $this->sam, $this->kim);
        $this->groupB = StoredTenants::addGroup($container, $this->tenantB, 'Pruners', $this->lee);
        $this->roleA = StoredTenants::addRole($container, $this->tenantA, 'Greeters', [RolePermission::ManageMembers]);
        $this->roleB = StoredTenants::addRole($container, $this->tenantB, 'Greeters', []);
        $this->toSam = StoredTenants::assignRole($container, $this->tenantA, $this->roleA, $this->sam);
        $this->toGroup = StoredTenants::assignRole($container, $this->tenantA, $this->roleA, $this->groupA);
        $this->toLee = StoredTenants::assignRole($container, $this->tenantB, $this->roleB, $this->lee);
    }

    public function testInsideATenantOnlyItsAssignmentsAreVisibleAndOutsideNone(): void
    {
        self::assertSame([$this->toSam->toRfc4122(), $this->toGroup->toRfc4122()], $this->visible($this->tenantA, 'role_assignment', 'id'));
        self::assertSame([$this->toLee->toRfc4122()], $this->visible($this->tenantB, 'role_assignment', 'id'));
        self::assertSame([], $this->visible(null, 'role_assignment', 'id'));
    }

    public function testAnAssignmentOfAnotherTenantIsNeitherChangedDeletedNorInserted(): void
    {
        $row = ['id' => $this->toLee->toRfc4122()];
        foreach ([$this->tenantA, null] as $tenant) {
            self::assertSame(0, $this->inTenant($tenant, fn(): int|string => $this->connection()->update('role_assignment', ['created_at' => '2026-12-23 09:00:00+00'], $row)));
            self::assertSame(0, $this->inTenant($tenant, fn(): int|string => $this->connection()->delete('role_assignment', $row)));
            self::assertSame('42501', $this->sqlStateOf(fn(): int|string => $this->inTenant($tenant, fn(): int|string => $this->insert($this->tenantB, $this->roleB, ['group' => [$this->tenantB, $this->groupB]]))));
        }
    }

    public function testARoleIsAssignedInsideItsTenantOnly(): void
    {
        $lee = $this->membershipOf($this->tenantB, $this->lee);
        $kim = $this->membershipOf($this->tenantA, $this->kim);
        /** @param array<string, array{Ulid, Ulid}> $assignee */
        $insert = fn(Ulid $role, array $assignee): ?string => $this->sqlStateOf(fn(): int|string => $this->inTenant($this->tenantA, fn(): int|string => $this->insert($this->tenantA, $role, $assignee)));

        self::assertSame('23514', $insert($this->roleA, ['membership' => [$this->tenantB, $lee]]), 'A membership of another tenant is refused past row-level security.');
        self::assertSame('23514', $insert($this->roleA, ['group' => [$this->tenantB, $this->groupB]]));
        self::assertSame('23503', $insert($this->roleA, ['membership' => [$this->tenantA, $lee]]));
        self::assertSame('23503', $insert($this->roleA, ['group' => [$this->tenantA, $this->groupB]]));
        self::assertSame('23503', $insert($this->roleB, ['membership' => [$this->tenantA, $kim]]));
    }

    public function testAnAssignmentNamesOneAssigneeOnceAndKeepsWhatItNames(): void
    {
        $sam = $this->membershipOf($this->tenantA, $this->sam);
        $kim = $this->membershipOf($this->tenantA, $this->kim);
        /** @param array<string, array{Ulid, Ulid}> $assignee */
        $insert = fn(array $assignee): ?string => $this->sqlStateOf(fn(): int|string => $this->inTenant($this->tenantA, fn(): int|string => $this->insert($this->tenantA, $this->roleA, $assignee)));

        self::assertSame('23514', $insert([]));
        self::assertSame('23514', $insert(['membership' => [$this->tenantA, $kim], 'group' => [$this->tenantA, $this->groupA]]));
        self::assertSame('23505', $insert(['membership' => [$this->tenantA, $sam]]));
        self::assertSame('23505', $insert(['group' => [$this->tenantA, $this->groupA]]));
        self::assertNull($insert(['membership' => [$this->tenantA, $kim]]));
        foreach ([['role', $this->roleB], ['membership', $this->membershipOf($this->tenantB, $this->lee)]] as [$table, $id]) {
            self::assertSame('23503', $this->sqlStateOf(fn(): int|string => $this->inTenant($this->tenantB, fn(): int|string => $this->connection()->delete($table, ['id' => $id->toRfc4122()]))));
        }
    }

    public function testTheRepositoryFindsTheAssignmentsOfItsTenantOnly(): void
    {
        $repository = self::getContainer()->get(RoleAssignmentRepository::class);
        self::assertInstanceOf(RoleAssignmentRepository::class, $repository);
        [$sam, $group] = [(string) $this->toSam, (string) $this->toGroup];

        $found = $this->inTenant($this->tenantA, function () use ($repository): array {
            $a = $this->tenantA;

            return [
                [$repository->findForShare($a, $this->toSam), $repository->findForShare($a, $this->toLee), $repository->toMemberForUpdate($a, $this->roleA, $this->sam), $repository->toMemberForUpdate($a, $this->roleA, $this->kim), $repository->toGroupForUpdate($a, $this->roleA, $this->groupA), $repository->toGroupForUpdate($a, $this->roleB, $this->groupA)],
                $repository->ofRoleForUpdate($a, $this->roleA),
                $repository->ofRoleForShare($a, $this->roleA),
                $repository->ofMemberForUpdate($a, $this->sam),
                $repository->ofGroupForUpdate($a, $this->groupA),
                $repository->ofGroup($a, $this->groupA),
                $repository->reaching($a, $this->sam),
                $repository->reaching($a, $this->kim),
                $repository->ofRoleAfter($a, $this->roleA, null, 1),
                $repository->ofRoleAfter($a, $this->roleA, $this->toSam, 5),
                $repository->ofRoleBefore($a, $this->roleA, RoleAssignment::newId(), 5),
                $repository->ofRoleForShare($this->tenantB, $this->roleB),
                $repository->reaching($this->tenantB, $this->lee),
            ];
        });
        self::assertSame(
            [[$sam, null, $sam, null, $group, null], [$sam, $group], [$sam, $group], [$sam], [$group], [$group], [$sam, $group], [$group], [$sam], [$group], [$group, $sam], [], []],
            array_map(static fn(array $page): array => array_map(static fn(mixed $assignment): ?string => $assignment instanceof RoleAssignment ? (string) $assignment->id() : null, $page), $found),
        );

        $counts = $this->inTenant($this->tenantA, fn(): array => [$repository->assigneesOf($this->tenantA, $this->roleA), $repository->assigneesOf($this->tenantB, $this->roleB)]);
        self::assertEquals([new RoleAssignees(1, 1), new RoleAssignees(0, 0)], $counts);
        $this->inTenant($this->tenantA, fn() => $repository->removeAll($this->tenantA, $this->roleA));
        self::assertSame([[], [$this->toLee->toRfc4122()]], [$this->visible($this->tenantA, 'role_assignment', 'id'), $this->visible($this->tenantB, 'role_assignment', 'id')]);
    }

    /**
     * @param array<string, array{Ulid, Ulid}> $assignee the tenant and the id of the membership or the group, by its name
     */
    private function insert(Ulid $tenantId, Ulid $roleId, array $assignee): int|string
    {
        $row = ['tenant_id' => $tenantId->toRfc4122(), 'id' => RoleAssignment::newId()->toRfc4122(), 'role_id' => $roleId->toRfc4122(), 'created_at' => '2026-12-23 16:00:00+00'];
        foreach ($assignee as $name => [$tenant, $id]) {
            $row += [$name . '_tenant_id' => $tenant->toRfc4122(), $name . '_id' => $id->toRfc4122()];
        }

        return $this->connection()->insert('role_assignment', $row);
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
