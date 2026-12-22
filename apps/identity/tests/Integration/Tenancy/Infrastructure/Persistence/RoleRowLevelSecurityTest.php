<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\DoctrineRoleRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * The row-level security and the constraints of the role table, through the tenant connection of the app role. Tenant A
 * has the role Volunteers and the default auditor, tenant B another role Volunteers.
 */
#[CoversClass(DoctrineRoleRepository::class)]
final class RoleRowLevelSecurityTest extends KernelTestCase
{
    private Ulid $tenantA;
    private Ulid $tenantB;
    private Ulid $volunteersA;
    private Ulid $auditorA;
    private Ulid $volunteersB;

    protected function setUp(): void
    {
        $this->tenantA = StoredTenants::create(self::getContainer());
        $this->tenantB = StoredTenants::create(self::getContainer());
        $this->volunteersA = StoredTenants::addRole(self::getContainer(), $this->tenantA, 'Volunteers', [RolePermission::ViewAuditLog, RolePermission::ManageMembers]);
        $this->auditorA = StoredTenants::addDefaultRole(self::getContainer(), $this->tenantA, DefaultRole::Auditor);
        $this->volunteersB = StoredTenants::addRole(self::getContainer(), $this->tenantB, 'Volunteers', []);
    }

    public function testInsideATenantOnlyItsRolesAreVisible(): void
    {
        self::assertSame([$this->volunteersA->toRfc4122(), $this->auditorA->toRfc4122()], $this->visible($this->tenantA));
        self::assertSame([$this->volunteersB->toRfc4122()], $this->visible($this->tenantB));
    }

    public function testOutsideEveryTenantNoRoleIsVisible(): void
    {
        self::assertSame([], $this->visible(null));
    }

    public function testInsideATenantARoleOfAnotherTenantIsNeitherChangedNorDeleted(): void
    {
        $id = ['id' => $this->volunteersB->toRfc4122()];

        self::assertSame(0, $this->inTenant($this->tenantA, fn(): int|string => $this->connection()->update('role', ['name' => 'Taken over'], $id)));
        self::assertSame(0, $this->inTenant($this->tenantA, fn(): int|string => $this->connection()->delete('role', $id)));
        self::assertSame(0, $this->inTenant(null, fn(): int|string => $this->connection()->delete('role', $id)));
        self::assertSame([$this->volunteersB->toRfc4122()], $this->visible($this->tenantB));
    }

    public function testInsideATenantNoRoleOfAnotherTenantIsInserted(): void
    {
        self::assertSame('42501', $this->sqlStateOf(fn(): int|string => $this->inTenant($this->tenantA, fn(): int|string => $this->insert($this->tenantB, name: 'Intruders', permissions: '[]'))));
        self::assertSame('42501', $this->sqlStateOf(fn(): int|string => $this->inTenant($this->tenantA, fn(): int|string => $this->insert($this->tenantB, default: 'administrator'))));
    }

    public function testOutsideEveryTenantOnlyADefaultRoleIsInserted(): void
    {
        self::assertSame('42501', $this->sqlStateOf(fn(): int|string => $this->inTenant(null, fn(): int|string => $this->insert($this->tenantB, name: 'Intruders', permissions: '[]'))));

        self::assertSame(1, $this->inTenant(null, fn(): int|string => $this->insert($this->tenantB, default: 'administrator')));
        self::assertCount(2, $this->visible($this->tenantB));
    }

    public function testATenantHasEachDefaultRoleAndEachNameOnce(): void
    {
        self::assertSame('23505', $this->sqlStateOf(fn(): int|string => $this->inTenant($this->tenantA, fn(): int|string => $this->insert($this->tenantA, default: 'auditor'))));
        self::assertSame('23505', $this->sqlStateOf(fn(): int|string => $this->inTenant($this->tenantA, fn(): int|string => $this->insert($this->tenantA, name: 'Volunteers', permissions: '[]'))));
    }

    #[TestWith([null, null, null], 'neither a default role nor one with a name')]
    #[TestWith([null, 'Volunteers of the spring', null], 'a name without permissions')]
    #[TestWith(['administrator', 'Administrators', '[]'], 'a default role with a name and permissions of its own')]
    #[TestWith(['gardener', null, null], 'an unknown default role')]
    public function testARoleIsADefaultRoleOrHasANameAndPermissions(?string $default, ?string $name, ?string $permissions): void
    {
        self::assertSame('23514', $this->sqlStateOf(fn(): int|string => $this->inTenant($this->tenantA, fn(): int|string => $this->insert($this->tenantA, $default, $name, $permissions))));
    }

    public function testTheRepositoryFindsTheRolesOfItsTenantOnly(): void
    {
        $roles = self::getContainer()->get(RoleRepository::class);
        self::assertInstanceOf(RoleRepository::class, $roles);
        $id = static fn(?Role $role): ?string => null === $role ? null : (string) $role->id();

        self::assertSame(
            [(string) $this->volunteersA, null, (string) $this->volunteersA, null, (string) $this->auditorA],
            $this->inTenant($this->tenantA, fn(): array => [
                $id($roles->find($this->tenantA, $this->volunteersA)),
                $id($roles->find($this->tenantA, $this->volunteersB)),
                $id($roles->findNamed($this->tenantA, 'Volunteers')),
                $id($roles->findNamed($this->tenantA, 'volunteers')),
                $id($roles->findForUpdate($this->tenantA, $this->auditorA)),
            ]),
        );
        self::assertSame(
            [RolePermission::ManageMembers, RolePermission::ViewAuditLog],
            $this->inTenant($this->tenantA, fn(): ?array => $roles->findForShare($this->tenantA, $this->volunteersA)?->permissions()),
        );
        self::assertSame(
            [[(string) $this->volunteersA, (string) $this->auditorA], [(string) $this->auditorA], [(string) $this->auditorA, (string) $this->volunteersA], [(string) $this->auditorA]],
            $this->inTenant($this->tenantA, fn(): array => array_map(static fn(array $page): array => array_map($id, $page), [
                $roles->ofTenantForShare($this->tenantA),
                $roles->ofTenantAfter($this->tenantA, $this->volunteersA, 5),
                $roles->ofTenantBefore($this->tenantA, Role::newId(), 5),
                $roles->ofTenantBefore($this->tenantA, Role::newId(), 1),
            ])),
        );
        self::assertSame([[], null], $this->inTenant($this->tenantA, fn(): array => [$roles->ofTenantForShare($this->tenantB), $roles->findForUpdate($this->tenantB, $this->volunteersB)]));
    }

    private function insert(Ulid $tenantId, ?string $default = null, ?string $name = null, ?string $permissions = null): int|string
    {
        return $this->connection()->insert('role', [
            'tenant_id' => $tenantId->toRfc4122(),
            'id' => Role::newId()->toRfc4122(),
            'default_role' => $default,
            'name' => $name,
            'permissions' => $permissions,
            'version' => 1,
            'created_at' => '2026-12-22 09:00:00+00',
            'updated_at' => '2026-12-22 09:00:00+00',
        ]);
    }

    /**
     * @return list<string> the visible roles in the order of their ids
     */
    private function visible(?Ulid $tenantId): array
    {
        /** @var list<string> */
        return $this->inTenant($tenantId, fn(): array => $this->connection()->createQueryBuilder()->select('id')->from('role')->orderBy('id')->fetchFirstColumn());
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
