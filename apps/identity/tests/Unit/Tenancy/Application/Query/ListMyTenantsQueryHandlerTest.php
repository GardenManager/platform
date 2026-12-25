<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Query;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Query\ListMyTenantsQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListMyTenantsQueryHandler;
use GardenManager\Identity\Tenancy\Application\View\MyTenantsView;
use GardenManager\Identity\Tenancy\Application\View\MyTenantView;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryMembershipRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationAdminRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryTenantRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ListMyTenantsQueryHandler::class)]
#[CoversClass(ListMyTenantsQuery::class)]
#[CoversClass(MyTenantsView::class)]
#[CoversClass(MyTenantView::class)]
final class ListMyTenantsQueryHandlerTest extends TestCase
{
    private InMemoryTenantRepository $tenants;
    private InMemoryMembershipRepository $memberships;
    private InMemoryOrganizationAdminRepository $admins;
    private Organization $organization;
    private Uuid $alice;
    /**
     * @var list<Ulid> the tenants of alice in ascending order
     */
    private array $ofAlice = [];
    /**
     * @var list<Ulid> the tenants of bob in ascending order, in the organization of those of alice
     */
    private array $ofBob = [];

    protected function setUp(): void
    {
        $this->memberships = new InMemoryMembershipRepository();
        $this->admins = new InMemoryOrganizationAdminRepository();
        $this->tenants = new InMemoryTenantRepository($this->memberships, $this->admins);
        $this->organization = Organization::create(Organization::newId(), 'Riverside Allotments', new DateTimeImmutable());
        $this->alice = Uuid::v4();
        $bob = Uuid::v4();
        foreach (range(1, 5) as $number) {
            $this->ofAlice[] = $this->tenantOf($this->alice, sprintf('Plot %d', $number));
            $this->ofBob[] = $this->tenantOf($bob, sprintf('Field %d', $number));
        }
    }

    public function testTheFirstPageHoldsTheFirstTenantsOfThePrincipalAndTheCursorOfTheNext(): void
    {
        $page = $this->list();

        self::assertSame([
            [(string) $this->aliceTenant(0), 'Plot 1', 'active', 'member'],
            [(string) $this->aliceTenant(1), 'Plot 2', 'active', 'member'],
        ], self::items($page));
        self::assertEquals($this->aliceTenant(1), $page->nextAfter);
        self::assertNull($page->previousBefore);
    }

    public function testThePagesAfterACursorWalkToTheLastTenant(): void
    {
        $second = $this->list(after: $this->aliceTenant(1));
        $last = $this->list(after: $this->aliceTenant(3));

        self::assertSame(['Plot 3', 'Plot 4'], self::names($second));
        self::assertEquals([$this->aliceTenant(3), $this->aliceTenant(2)], [$second->nextAfter, $second->previousBefore]);
        self::assertSame(['Plot 5'], self::names($last));
        self::assertEquals([null, $this->aliceTenant(4)], [$last->nextAfter, $last->previousBefore]);
    }

    public function testThePageBeforeACursorWalksBackToTheFirstTenant(): void
    {
        $back = $this->list(before: $this->aliceTenant(4));
        $first = $this->list(before: $this->aliceTenant(2));

        self::assertSame(['Plot 3', 'Plot 4'], self::names($back));
        self::assertEquals([$this->aliceTenant(3), $this->aliceTenant(2)], [$back->nextAfter, $back->previousBefore]);
        self::assertSame(['Plot 1', 'Plot 2'], self::names($first));
        self::assertEquals([$this->aliceTenant(1), null], [$first->nextAfter, $first->previousBefore]);
    }

    public function testTheTenantsOfAnAdministeredOrganizationJoinThePagesInTheOrderOfTheirIdsMarkedAsSuch(): void
    {
        $carol = Uuid::v4();
        $parks = $this->organizationAdministeredBy($carol, 'Parks Department');
        $administered = [$this->tenantIn($parks, 'Riverside Park'), $this->tenantIn($parks, 'Hillside Park')];
        $own = $this->tenantOf($carol, 'Balcony');

        $items = [];
        for ($page = $this->list(Principal::user($carol)); ; $page = $this->list(Principal::user($carol), after: $page->nextAfter)) {
            $items = [...$items, ...self::items($page)];
            if (null === $page->nextAfter) {
                break;
            }
        }

        $expected = [
            [(string) $administered[0], 'Riverside Park', 'active', 'organization-admin'],
            [(string) $administered[1], 'Hillside Park', 'active', 'organization-admin'],
            [(string) $own, 'Balcony', 'active', 'member'],
        ];
        usort($expected, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        self::assertSame($expected, $items);
    }

    public function testATenantOfAMembershipInAnAdministeredOrganizationIsListedOnceAsAMember(): void
    {
        $this->admins->add(OrganizationAdmin::first($this->organization, OrganizationAdmin::newId(), $this->alice, new DateTimeImmutable()));

        $page = new ListMyTenantsQueryHandler($this->tenants, 50)(new ListMyTenantsQuery(Principal::user($this->alice)));

        $expected = [];
        foreach ($this->ofAlice as $tenant) {
            $expected[(string) $tenant] = 'member';
        }
        foreach ($this->ofBob as $tenant) {
            $expected[(string) $tenant] = 'organization-admin';
        }
        ksort($expected);
        $listed = [];
        foreach ($page->items as $tenant) {
            $listed[(string) $tenant->id] = $tenant->access;
        }
        self::assertSame($expected, $listed);
        self::assertCount(10, $page->items);
    }

    public function testAnAdminSeesNoTenantOfAnotherOrganization(): void
    {
        $dana = Uuid::v4();
        $this->organizationAdministeredBy($dana, 'Allotment Society');

        self::assertEquals(new MyTenantsView([], null, null), $this->list(Principal::user($dana)));
    }

    public function testAPrincipalWithoutMembershipsHasAnEmptyPage(): void
    {
        $page = $this->list(Principal::user(Uuid::v4()));

        self::assertEquals(new MyTenantsView([], null, null), $page);
    }

    public function testAPageEndsWhereItsTenantsEnd(): void
    {
        $page = new ListMyTenantsQueryHandler($this->tenants, 5)(new ListMyTenantsQuery(Principal::user($this->alice)));

        self::assertCount(5, $page->items);
        self::assertEquals([null, null], [$page->nextAfter, $page->previousBefore]);
    }

    public function testAServiceHasNoTenants(): void
    {
        $this->expectException(NotAUser::class);

        $this->list(Principal::service('audit'));
    }

    public function testAPageStartsAfterATenantOrEndsBeforeOneButNotBoth(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ListMyTenantsQuery(Principal::user($this->alice), new Ulid(), new Ulid());
    }

    public function testThePrincipalNeedsNoPermissionToListItsOwnTenants(): void
    {
        self::assertCount(1, new ReflectionClass(ListMyTenantsQuery::class)->getAttributes(NoPermissionRequired::class));
    }

    private function aliceTenant(int $number): Ulid
    {
        $tenant = $this->ofAlice[$number] ?? null;
        self::assertNotNull($tenant);

        return $tenant;
    }

    private function list(?Principal $principal = null, ?Ulid $after = null, ?Ulid $before = null): MyTenantsView
    {
        return new ListMyTenantsQueryHandler($this->tenants, 2)(new ListMyTenantsQuery($principal ?? Principal::user($this->alice), $after, $before));
    }

    private function tenantOf(Uuid $userId, string $name): Ulid
    {
        $now = new DateTimeImmutable();
        $tenant = Tenants::active(Tenant::newId(), $this->organization, $name, $now);
        $this->tenants->add($tenant);
        $this->memberships->add(Membership::owner($tenant, Membership::newId(), $userId, $now));

        return $tenant->tenantId();
    }

    private function organizationAdministeredBy(Uuid $userId, string $name): Organization
    {
        $now = new DateTimeImmutable();
        $organization = Organization::create(Organization::newId(), $name, $now);
        $this->admins->add(OrganizationAdmin::first($organization, OrganizationAdmin::newId(), $userId, $now));

        return $organization;
    }

    private function tenantIn(Organization $organization, string $name): Ulid
    {
        $tenant = Tenants::active(Tenant::newId(), $organization, $name, new DateTimeImmutable());
        $this->tenants->add($tenant);

        return $tenant->tenantId();
    }

    /**
     * @return list<array{string, string, string, string}>
     */
    private static function items(MyTenantsView $page): array
    {
        return array_map(static fn(MyTenantView $tenant): array => [(string) $tenant->id, $tenant->name, $tenant->status, $tenant->access], $page->items);
    }

    /**
     * @return list<string>
     */
    private static function names(MyTenantsView $page): array
    {
        return array_map(static fn(MyTenantView $tenant): string => $tenant->name, $page->items);
    }
}
