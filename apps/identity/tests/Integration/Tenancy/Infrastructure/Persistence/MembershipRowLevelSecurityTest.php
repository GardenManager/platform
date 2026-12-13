<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use GardenManager\Identity\Tests\Fixture\Tenancy\ActingPrincipal;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * The row-level security of the membership table and of the tenants of a user, through the tenant connection of the
 * app role. Alice owns tenant A, Bob owns tenant B, and Alice is also a member of tenant B.
 */
#[CoversNothing]
final class MembershipRowLevelSecurityTest extends KernelTestCase
{
    private Uuid $alice;
    private Uuid $bob;
    private Ulid $tenantA;
    private Ulid $tenantB;

    protected function setUp(): void
    {
        $this->alice = Uuid::v4();
        $this->bob = Uuid::v4();
        $this->tenantA = StoredTenants::create(self::getContainer(), owner: $this->alice);
        $this->tenantB = StoredTenants::create(self::getContainer(), owner: $this->bob);
        $this->inTenant($this->tenantB, null, fn(): int|string => $this->connection()->insert('membership', $this->row($this->tenantB, $this->alice)));
    }

    protected function tearDown(): void
    {
        ActingPrincipal::forget(self::getContainer());
        parent::tearDown();
    }

    public function testThePrincipalIsATransactionSetting(): void
    {
        self::assertSame(
            [$this->alice->toRfc4122(), ''],
            [
                $this->inTenant(null, $this->alice, fn(): mixed => $this->connection()->fetchOne("SELECT current_setting('app.principal_id', true)")),
                $this->inTenant(null, null, fn(): mixed => $this->connection()->fetchOne("SELECT current_setting('app.principal_id', true)")),
            ],
        );
    }

    public function testInsideTenantAOnlyTheMembershipsOfTenantAAreVisible(): void
    {
        self::assertSame([[$this->tenantA->toRfc4122(), $this->alice->toRfc4122()]], $this->memberships($this->tenantA, null));
    }

    public function testInsideTenantAThePrincipalSeesNoMembershipOfTenantB(): void
    {
        self::assertSame([[$this->tenantA->toRfc4122(), $this->alice->toRfc4122()]], $this->memberships($this->tenantA, $this->alice));
        self::assertSame([[$this->tenantA->toRfc4122(), $this->alice->toRfc4122()]], $this->memberships($this->tenantA, $this->bob));
    }

    public function testOutsideATenantAUserSeesOnlyTheirOwnMembershipsOfEveryTenant(): void
    {
        self::assertEqualsCanonicalizing(
            [[$this->tenantA->toRfc4122(), $this->alice->toRfc4122()], [$this->tenantB->toRfc4122(), $this->alice->toRfc4122()]],
            $this->memberships(null, $this->alice),
        );
        self::assertSame([[$this->tenantB->toRfc4122(), $this->bob->toRfc4122()]], $this->memberships(null, $this->bob));
    }

    public function testOutsideATenantAUserNamingAnotherUserSeesNothingOfTheirs(): void
    {
        $ofBob = $this->inTenant(null, $this->alice, fn(): mixed => $this->connection()->fetchOne('SELECT count(*) FROM membership WHERE user_id = ?', [$this->bob->toRfc4122()]));

        self::assertSame(0, $ofBob);
    }

    public function testWithoutATenantAndAPrincipalNoMembershipIsVisible(): void
    {
        self::assertSame([], $this->memberships(null, null));
    }

    public function testOutsideATenantAUserCanNeitherChangeNorRemoveTheirMemberships(): void
    {
        $updated = $this->inTenant(null, $this->alice, fn(): int|string => $this->connection()->update('membership', ['created_at' => '2026-01-01 00:00:00+00'], ['user_id' => $this->alice->toRfc4122()]));
        $deleted = $this->inTenant(null, $this->alice, fn(): int|string => $this->connection()->delete('membership', ['user_id' => $this->alice->toRfc4122()]));

        self::assertSame([0, 0], [$updated, $deleted]);
        self::assertCount(2, $this->memberships(null, $this->alice));
    }

    public function testOutsideATenantAUserAddsOnlyTheirOwnOwnerMembership(): void
    {
        $tenant = StoredTenants::create(self::getContainer());
        $carol = Uuid::v4();
        StoredTenants::storeUser(self::getContainer(), $carol);

        $ofAnother = $this->failure(fn(): int|string => $this->inTenant(null, $this->alice, fn(): int|string => $this->connection()->insert('membership', $this->row($tenant, $carol))));
        $withoutPrincipal = $this->failure(fn(): int|string => $this->inTenant(null, null, fn(): int|string => $this->connection()->insert('membership', $this->row($tenant, $carol))));
        $own = $this->inTenant(null, $carol, fn(): int|string => $this->connection()->insert('membership', $this->row($tenant, $carol)));

        self::assertRowLevelSecurityViolation($ofAnother);
        self::assertRowLevelSecurityViolation($withoutPrincipal);
        self::assertSame(1, $own);
        self::assertSame([[$tenant->toRfc4122(), $carol->toRfc4122()]], $this->memberships($tenant, null));
    }

    public function testInsideTenantANoMembershipOfTenantBCanBeInserted(): void
    {
        $carol = Uuid::v4();
        StoredTenants::storeUser(self::getContainer(), $carol);

        $failure = $this->failure(fn(): int|string => $this->inTenant($this->tenantA, $carol, fn(): int|string => $this->connection()->insert('membership', $this->row($this->tenantB, $carol))));

        self::assertRowLevelSecurityViolation($failure);
    }

    public function testAMembershipNeedsAUserRecord(): void
    {
        $failure = $this->failure(fn(): int|string => $this->inTenant($this->tenantA, null, fn(): int|string => $this->connection()->insert('membership', $this->row($this->tenantA, Uuid::v4()))));

        self::assertInstanceOf(DriverException::class, $failure);
        self::assertSame('23503', $failure->getSQLState());
        self::assertStringContainsString('membership_user_id', $failure->getMessage());
    }

    public function testAUserHasOneMembershipPerTenant(): void
    {
        $failure = $this->failure(fn(): int|string => $this->inTenant($this->tenantA, null, fn(): int|string => $this->connection()->insert('membership', $this->row($this->tenantA, $this->alice))));

        self::assertInstanceOf(DriverException::class, $failure);
        self::assertSame('23505', $failure->getSQLState());
        self::assertStringContainsString('membership_tenant_user', $failure->getMessage());
    }

    public function testOutsideATenantAUserSeesTheTenantsOfTheirMembershipsOnly(): void
    {
        $alone = StoredTenants::create(self::getContainer());

        self::assertEqualsCanonicalizing([$this->tenantA->toRfc4122(), $this->tenantB->toRfc4122()], $this->tenants(null, $this->alice));
        self::assertSame([$this->tenantB->toRfc4122()], $this->tenants(null, $this->bob));
        self::assertSame([], $this->tenants(null, null));
        self::assertNotContains($alone->toRfc4122(), $this->tenants(null, $this->alice));
    }

    public function testInsideTenantAAMemberOfTenantBSeesOnlyTenantA(): void
    {
        self::assertSame([$this->tenantA->toRfc4122()], $this->tenants($this->tenantA, $this->alice));
    }

    public function testOutsideATenantAUserCanNeitherChangeNorRemoveTheirTenants(): void
    {
        $updated = $this->inTenant(null, $this->alice, fn(): int|string => $this->connection()->update('tenant', ['name' => 'Taken over'], ['tenant_id' => $this->tenantA->toRfc4122()]));
        $deleted = $this->inTenant(null, $this->alice, fn(): int|string => $this->connection()->delete('tenant', ['tenant_id' => $this->tenantA->toRfc4122()]));

        self::assertSame([0, 0], [$updated, $deleted]);
        self::assertSame('North plots', $this->inTenant($this->tenantA, null, fn(): mixed => $this->connection()->fetchOne('SELECT name FROM tenant')));
    }

    public function testTheMembershipTableForcesItsPoliciesOnEveryRole(): void
    {
        $tenant = "(tenant_id = (NULLIF(current_setting('app.tenant_id'::text, true), ''::text))::uuid)";
        $outside = "(NULLIF(current_setting('app.tenant_id'::text, true), ''::text) IS NULL)";
        $principal = "(user_id = (NULLIF(current_setting('app.principal_id'::text, true), ''::text))::uuid)";

        self::assertSame([
            ['enabled' => true, 'forced' => true, 'policy' => 'membership_creation', 'command' => 'a', 'using' => null, 'check' => sprintf("(%s AND %s AND ((role)::text = 'owner'::text))", $outside, $principal)],
            ['enabled' => true, 'forced' => true, 'policy' => 'principal_access', 'command' => 'r', 'using' => sprintf('(%s AND %s)', $outside, $principal), 'check' => null],
            ['enabled' => true, 'forced' => true, 'policy' => 'tenant_isolation', 'command' => '*', 'using' => $tenant, 'check' => $tenant],
        ], $this->policiesOf('membership'));
    }

    public function testTheTenantTableShowsAUserTheTenantsOfTheirMembershipsOnlyForReading(): void
    {
        $policy = array_values(array_filter($this->policiesOf('tenant'), static fn(array $policy): bool => 'principal_access' === ($policy['policy'] ?? null)));

        self::assertCount(1, $policy);
        self::assertSame(['r', null], [$policy[0]['command'] ?? null, $policy[0]['check'] ?? null]);
    }

    #[TestWith(['identity_app'])]
    #[TestWith(['identity_system'])]
    public function testTheAppAndSystemRolesHaveRowAccessAndNothingElse(string $role): void
    {
        $privileges = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER', 'MAINTAIN'];
        $granted = $this->inTenant(null, null, fn(): array => array_map(
            fn(string $privilege): mixed => $this->connection()->fetchOne('SELECT has_table_privilege(?, ?, ?)', [$role, 'membership', $privilege]),
            $privileges,
        ));

        self::assertSame(['SELECT' => true, 'INSERT' => true, 'UPDATE' => true, 'DELETE' => true, 'TRUNCATE' => false, 'REFERENCES' => false, 'TRIGGER' => false, 'MAINTAIN' => false], array_combine($privileges, $granted));
    }

    private static function assertRowLevelSecurityViolation(?Throwable $failure): void
    {
        self::assertInstanceOf(DriverException::class, $failure);
        self::assertSame('42501', $failure->getSQLState());
        self::assertStringContainsString('new row violates row-level security policy for table "membership"', $failure->getMessage());
    }

    /**
     * @return list<array{string, string}> the tenant and the user of each visible membership
     */
    private function memberships(?Ulid $tenant, ?Uuid $principal): array
    {
        $rows = $this->inTenant($tenant, $principal, fn(): array => $this->connection()->createQueryBuilder()
            ->select('tenant_id', 'user_id')->from('membership')->orderBy('tenant_id')->addOrderBy('user_id')
            ->fetchAllNumeric());

        /** @var list<array{string, string}> */
        return $rows;
    }

    /**
     * @return list<string> the visible tenants
     */
    private function tenants(?Ulid $tenant, ?Uuid $principal): array
    {
        /** @var list<string> */
        return $this->inTenant($tenant, $principal, fn(): array => $this->connection()->createQueryBuilder()->select('tenant_id')->from('tenant')->orderBy('tenant_id')->fetchFirstColumn());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function policiesOf(string $table): array
    {
        return $this->inTenant(null, null, fn(): array => $this->connection()->fetchAllAssociative(<<<'SQL'
            SELECT c.relrowsecurity AS enabled, c.relforcerowsecurity AS forced, p.polname AS policy, p.polcmd AS command,
                   pg_get_expr(p.polqual, p.polrelid) AS using, pg_get_expr(p.polwithcheck, p.polrelid) AS check
            FROM pg_class c JOIN pg_policy p ON p.polrelid = c.oid
            WHERE c.relname = ?
            ORDER BY p.polname
            SQL, [$table]));
    }

    /**
     * @return array<string, string>
     */
    private function row(Ulid $tenant, Uuid $user): array
    {
        return [
            'tenant_id' => $tenant->toRfc4122(),
            'id' => new Ulid()->toRfc4122(),
            'user_id' => $user->toRfc4122(),
            'role' => 'owner',
            'created_at' => '2026-12-13 09:00:00+00',
        ];
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function inTenant(?Ulid $tenant, ?Uuid $principal, callable $work): mixed
    {
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        if (null !== $tenant) {
            $context->enter($tenant);
        }
        null === $principal ? ActingPrincipal::forget(self::getContainer()) : ActingPrincipal::is(self::getContainer(), $principal);
        try {
            return $transaction->run($work);
        } finally {
            $context->reset();
            ActingPrincipal::forget(self::getContainer());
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
