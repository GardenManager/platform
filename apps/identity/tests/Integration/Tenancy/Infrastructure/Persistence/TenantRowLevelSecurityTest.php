<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Persistence\Exception\TenantResultCache;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * The row-level security of the tenant table, through the tenant connection of the app role.
 */
#[CoversNothing]
final class TenantRowLevelSecurityTest extends KernelTestCase
{
    private Ulid $tenantA;
    private Ulid $tenantB;

    protected function setUp(): void
    {
        $this->tenantA = StoredTenants::create(self::getContainer());
        $this->tenantB = StoredTenants::create(self::getContainer());
    }

    public function testTheTenantConnectionIsTheAppRole(): void
    {
        self::assertSame('identity_app', $this->inTenant(null, fn(): mixed => $this->connection()->fetchOne('SELECT current_user')));
    }

    #[TestWith([null])]
    #[TestWith(['shared'])]
    public function testTheSameQueryRefusesCachingAndSeesOnlyItsOwnRowsInBothTenants(?string $key): void
    {
        $cache = new ArrayAdapter();
        $profile = new QueryCacheProfile(60, $key, $cache);
        $query = $this->connection()->createQueryBuilder()->select('tenant_id')->from('tenant');

        foreach ([$this->tenantA, $this->tenantB, null] as $tenant) {
            $this->inTenant($tenant, function () use ($query, $profile, $tenant): void {
                $failure = $this->failure(static fn(): array => $query->enableResultCache($profile)->fetchFirstColumn());
                self::assertInstanceOf(TenantResultCache::class, $failure);
                self::assertSame(null === $tenant ? [] : [$tenant->toRfc4122()], $query->disableResultCache()->fetchFirstColumn());
            });
        }
        self::assertSame([], $cache->getValues());
    }

    public function testInsideTenantAOnlyTheRowOfTenantAIsVisible(): void
    {
        $visible = $this->inTenant($this->tenantA, fn(): array => $this->connection()->createQueryBuilder()->select('tenant_id')->from('tenant')->fetchFirstColumn());
        $tenantB = $this->inTenant($this->tenantA, fn(): mixed => $this->connection()->createQueryBuilder()
            ->select('tenant_id')->from('tenant')->where('tenant_id = :tenant')->setParameter('tenant', $this->tenantB->toRfc4122())
            ->fetchOne());

        self::assertSame([$this->tenantA->toRfc4122()], $visible);
        self::assertFalse($tenantB);
    }

    public function testInsideTenantANoRowCarryingTheTenantOfTenantBCanBeInserted(): void
    {
        $organization = $this->organizationOf($this->tenantA);

        $failure = $this->failure(fn(): int|string => $this->inTenant($this->tenantA, fn(): int|string => $this->connection()->insert('tenant', $this->row($this->tenantB, $organization))));

        self::assertRowLevelSecurityViolation($failure);
    }

    public function testInsideTenantATheRowOfTenantBCannotBeUpdatedOrDeleted(): void
    {
        $updated = $this->inTenant($this->tenantA, fn(): int|string => $this->connection()->update('tenant', ['name' => 'Taken over'], ['tenant_id' => $this->tenantB->toRfc4122()]));
        $deleted = $this->inTenant($this->tenantA, fn(): int|string => $this->connection()->delete('tenant', ['tenant_id' => $this->tenantB->toRfc4122()]));

        self::assertSame([0, 0], [$updated, $deleted]);
        self::assertSame('North plots', $this->inTenant($this->tenantB, fn(): mixed => $this->connection()->fetchOne('SELECT name FROM tenant')));
    }

    public function testInsideTenantAItsRowCannotBeMovedToAnotherTenant(): void
    {
        $failure = $this->failure(fn(): int|string => $this->inTenant($this->tenantA, fn(): int|string => $this->connection()->update(
            'tenant',
            ['tenant_id' => new Ulid()->toRfc4122()],
            ['tenant_id' => $this->tenantA->toRfc4122()],
        )));

        self::assertRowLevelSecurityViolation($failure);
    }

    public function testWithoutATenantTheTenantTableHasNoRow(): void
    {
        self::assertSame(['', 0], $this->inTenant(null, fn(): array => [
            $this->connection()->fetchOne("SELECT current_setting('app.tenant_id', true)"),
            $this->connection()->fetchOne('SELECT count(*) FROM tenant'),
        ]));
    }

    public function testWithTheSettingNeverMadeTheTenantTableHasNoRow(): void
    {
        $url = $_SERVER['DATABASE_URL'] ?? null;
        self::assertIsString($url);
        $fresh = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        try {
            $fresh->beginTransaction();
            self::assertSame([null, 0], [
                $fresh->fetchOne("SELECT current_setting('app.tenant_id', true)"),
                $fresh->fetchOne('SELECT count(*) FROM tenant'),
            ]);
            $fresh->rollBack();
        } finally {
            $fresh->close();
        }
    }

    public function testOrganizationsAreNotTenantData(): void
    {
        $organizationOfB = $this->organizationOf($this->tenantB);

        self::assertSame(1, $this->inTenant($this->tenantA, fn(): mixed => $this->connection()->fetchOne('SELECT count(*) FROM organization WHERE id = ?', [$organizationOfB])));
    }

    public function testTheTenantTableForcesItsPoliciesOnEveryRole(): void
    {
        $policies = $this->inTenant(null, fn(): array => $this->connection()->fetchAllAssociative(<<<'SQL'
            SELECT c.relrowsecurity AS enabled, c.relforcerowsecurity AS forced, p.polname AS policy, p.polcmd AS command,
                   pg_get_expr(p.polqual, p.polrelid) AS using, pg_get_expr(p.polwithcheck, p.polrelid) AS check
            FROM pg_class c JOIN pg_policy p ON p.polrelid = c.oid
            WHERE c.relname = 'tenant'
            ORDER BY p.polname
            SQL));
        $expression = "(tenant_id = (NULLIF(current_setting('app.tenant_id'::text, true), ''::text))::uuid)";

        $outside = "(NULLIF(current_setting('app.tenant_id'::text, true), ''::text) IS NULL)";
        $principal = "(NULLIF(current_setting('app.principal_id'::text, true), ''::text))::uuid";

        self::assertSame([
            ['enabled' => true, 'forced' => true, 'policy' => 'principal_access', 'command' => 'r', 'using' => sprintf(
                "(%s AND ((EXISTS ( SELECT\n   FROM membership\n  WHERE ((membership.tenant_id = tenant.tenant_id) AND (membership.user_id = %s)))) OR (EXISTS ( SELECT\n   FROM organization_admin\n  WHERE ((organization_admin.organization_id = tenant.organization_id) AND (organization_admin.user_id = %s))))))",
                $outside,
                $principal,
                $principal,
            ), 'check' => null],
            ['enabled' => true, 'forced' => true, 'policy' => 'tenant_creation', 'command' => 'a', 'using' => null, 'check' => "(NULLIF(current_setting('app.tenant_id'::text, true), ''::text) IS NULL)"],
            ['enabled' => true, 'forced' => true, 'policy' => 'tenant_isolation', 'command' => '*', 'using' => $expression, 'check' => $expression],
        ], $policies);
    }

    public function testOutsideAnyTenantATenantIsInsertedButNotSeen(): void
    {
        $tenant = new Ulid();
        $organization = $this->organizationOf($this->tenantA);
        $founder = Uuid::v4();
        StoredTenants::storeUser(self::getContainer(), $founder);

        $visible = $this->inTenant(null, function () use ($tenant, $organization, $founder): mixed {
            $this->connection()->insert('tenant', ['founder_id' => $founder->toRfc4122()] + $this->row($tenant, $organization));

            return $this->connection()->fetchOne('SELECT count(*) FROM tenant');
        });

        self::assertSame(0, $visible);
        self::assertSame(1, $this->inTenant($tenant, fn(): mixed => $this->connection()->fetchOne('SELECT count(*) FROM tenant')));
    }

    public function testOutsideAnyTenantNoTenantCanBeUpdatedOrDeleted(): void
    {
        $updated = $this->inTenant(null, fn(): int|string => $this->connection()->update('tenant', ['name' => 'Taken over'], ['tenant_id' => $this->tenantA->toRfc4122()]));
        $deleted = $this->inTenant(null, fn(): int|string => $this->connection()->delete('tenant', ['tenant_id' => $this->tenantA->toRfc4122()]));

        self::assertSame([0, 0], [$updated, $deleted]);
        self::assertSame('North plots', $this->inTenant($this->tenantA, fn(): mixed => $this->connection()->fetchOne('SELECT name FROM tenant')));
    }

    #[TestWith(['identity_app', 'tenant'])]
    #[TestWith(['identity_system', 'tenant'])]
    #[TestWith(['identity_app', 'organization'])]
    #[TestWith(['identity_system', 'organization'])]
    public function testTheAppAndSystemRolesHaveRowAccessAndNothingElse(string $role, string $table): void
    {
        $privileges = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER', 'MAINTAIN'];
        $granted = $this->inTenant(null, fn(): array => array_map(
            fn(string $privilege): mixed => $this->connection()->fetchOne('SELECT has_table_privilege(?, ?, ?)', [$role, $table, $privilege]),
            $privileges,
        ));

        self::assertSame(['SELECT' => true, 'INSERT' => true, 'UPDATE' => true, 'DELETE' => true, 'TRUNCATE' => false, 'REFERENCES' => false, 'TRIGGER' => false, 'MAINTAIN' => false], array_combine($privileges, $granted));
    }

    private static function assertRowLevelSecurityViolation(?Throwable $failure): void
    {
        self::assertInstanceOf(DriverException::class, $failure);
        self::assertSame('42501', $failure->getSQLState());
        self::assertStringContainsString('new row violates row-level security policy for table "tenant"', $failure->getMessage());
    }

    private function organizationOf(Ulid $tenant): string
    {
        $organization = $this->inTenant($tenant, fn(): mixed => $this->connection()->fetchOne('SELECT organization_id FROM tenant'));
        self::assertIsString($organization);

        return $organization;
    }

    /**
     * @return array<string, string>
     */
    private function row(Ulid $tenant, string $organization): array
    {
        return [
            'tenant_id' => $tenant->toRfc4122(),
            'organization_id' => $organization,
            'name' => 'Smuggled plots',
            'founder_id' => Uuid::v4()->toRfc4122(),
            'workflow_run' => new Ulid()->toRfc4122(),
            'run_started_at' => '2026-12-13 09:00:00+00',
            'status' => 'active',
            'created_at' => '2026-12-13 09:00:00+00',
            'updated_at' => '2026-12-13 09:00:00+00',
        ];
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function inTenant(?Ulid $tenant, callable $work): mixed
    {
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        if (null !== $tenant) {
            $context->enter($tenant);
        }
        try {
            return $transaction->run($work);
        } finally {
            $context->reset();
        }
    }

    private function failure(callable $work): ?Throwable
    {
        try {
            $work();
        } catch (Throwable $failure) {
            return $failure;
        }

        return null;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
