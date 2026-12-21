<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tests\Fixture\Tenancy\ActingPrincipal;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The tenants that the admins of their organization see outside any tenant, through the tenant connection of the app
 * role. Carol administers the parks with two tenants and is a member of neither; Dave administers the allotments with
 * one tenant, which Erin owns.
 */
#[CoversNothing]
final class AdministeredTenantRowLevelSecurityTest extends KernelTestCase
{
    private Uuid $carol;
    private Uuid $dave;
    private Uuid $erin;
    private Ulid $parks;
    /**
     * @var list<string> the tenants of the parks in the RFC 4122 form, in ascending order
     */
    private array $ofParks = [];
    private string $firstPark;
    private string $secondPark;
    private Ulid $allotment;

    protected function setUp(): void
    {
        $this->carol = Uuid::v4();
        $this->dave = Uuid::v4();
        $this->erin = Uuid::v4();
        $this->parks = StoredTenants::organization(self::getContainer(), $this->carol, 'Parks Department');
        $riverside = StoredTenants::create(self::getContainer(), name: 'Riverside Park', organizationId: $this->parks)->toRfc4122();
        $hillside = StoredTenants::create(self::getContainer(), name: 'Hillside Park', organizationId: $this->parks)->toRfc4122();
        $this->firstPark = min($riverside, $hillside);
        $this->secondPark = max($riverside, $hillside);
        $this->ofParks = [$this->firstPark, $this->secondPark];
        $allotments = StoredTenants::organization(self::getContainer(), $this->dave, 'Allotment Society');
        $this->allotment = StoredTenants::create(self::getContainer(), owner: $this->erin, organizationId: $allotments);
    }

    protected function tearDown(): void
    {
        ActingPrincipal::forget(self::getContainer());
        parent::tearDown();
    }

    public function testOutsideATenantAnAdminSeesTheTenantsOfTheOrganizationWithoutAMembership(): void
    {
        self::assertSame($this->ofParks, $this->tenants(null, $this->carol));
        self::assertSame([$this->allotment->toRfc4122()], $this->tenants(null, $this->dave));
    }

    public function testOutsideATenantAnAdminSeesNoTenantOfAnotherOrganization(): void
    {
        self::assertNotContains($this->allotment->toRfc4122(), $this->tenants(null, $this->carol));
        self::assertSame([], array_intersect($this->ofParks, $this->tenants(null, $this->dave)));
    }

    public function testOutsideATenantAMemberSeesOnlyTheTenantsOfTheirMemberships(): void
    {
        self::assertSame([$this->allotment->toRfc4122()], $this->tenants(null, $this->erin));
        self::assertSame([], $this->tenants(null, Uuid::v4()));
        self::assertSame([], $this->tenants(null, null));
    }

    public function testAnAdminSeesNoMembershipOfTheTenantsOfTheOrganization(): void
    {
        self::assertSame(0, $this->inTenant(null, $this->dave, fn(): mixed => $this->connection()->fetchOne('SELECT count(*) FROM membership')));
    }

    public function testInsideATenantTheAdminSeesNoOtherTenantOfTheOrganization(): void
    {
        self::assertSame([$this->firstPark], $this->tenants(Ulid::fromString($this->firstPark), $this->carol));
        self::assertSame([$this->secondPark], $this->tenants(Ulid::fromString($this->secondPark), $this->carol));
        self::assertSame([$this->secondPark], $this->tenants(Ulid::fromString($this->secondPark), $this->dave));
    }

    public function testAnAdminWhoseRowIsRemovedSeesTheTenantsNoMore(): void
    {
        $this->inTenant(null, null, fn(): int|string => $this->connection()->delete('organization_admin', ['organization_id' => $this->parks->toRfc4122(), 'user_id' => $this->carol->toRfc4122()]));

        self::assertSame([], $this->tenants(null, $this->carol));
    }

    public function testOutsideATenantAnAdminCanNeitherChangeNorRemoveTheTenants(): void
    {
        $updated = $this->inTenant(null, $this->carol, fn(): int|string => $this->connection()->update('tenant', ['name' => 'Taken over'], ['tenant_id' => $this->firstPark]));
        $deleted = $this->inTenant(null, $this->carol, fn(): int|string => $this->connection()->delete('tenant', ['tenant_id' => $this->secondPark]));

        self::assertSame([0, 0], [$updated, $deleted]);
        self::assertSame($this->ofParks, $this->tenants(null, $this->carol));
    }

    public function testTheTenantTableShowsTheTenantsOfMembershipsAndAdministeredOrganizationsOnlyForReading(): void
    {
        $outside = "(NULLIF(current_setting('app.tenant_id'::text, true), ''::text) IS NULL)";
        $principal = "(NULLIF(current_setting('app.principal_id'::text, true), ''::text))::uuid";
        $membership = sprintf("(EXISTS ( SELECT\n   FROM membership\n  WHERE ((membership.tenant_id = tenant.tenant_id) AND (membership.user_id = %s))))", $principal);
        $admin = sprintf("(EXISTS ( SELECT\n   FROM organization_admin\n  WHERE ((organization_admin.organization_id = tenant.organization_id) AND (organization_admin.user_id = %s))))", $principal);

        $policy = $this->inTenant(null, null, fn(): array|false => $this->connection()->fetchAssociative(<<<'SQL'
            SELECT p.polcmd AS command, pg_get_expr(p.polqual, p.polrelid) AS using, pg_get_expr(p.polwithcheck, p.polrelid) AS check
            FROM pg_class c JOIN pg_policy p ON p.polrelid = c.oid
            WHERE c.relname = 'tenant' AND p.polname = 'principal_access'
            SQL));

        self::assertSame(['command' => 'r', 'using' => sprintf('(%s AND (%s OR %s))', $outside, $membership, $admin), 'check' => null], $policy);
    }

    /**
     * @return list<string> the visible tenants in ascending order
     */
    private function tenants(?Ulid $tenant, ?Uuid $principal): array
    {
        /** @var list<string> */
        return $this->inTenant($tenant, $principal, fn(): array => $this->connection()->createQueryBuilder()->select('tenant_id')->from('tenant')->orderBy('tenant_id')->fetchFirstColumn());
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

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
