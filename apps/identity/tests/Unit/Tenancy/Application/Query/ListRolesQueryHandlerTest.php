<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Query;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\IdPage;
use GardenManager\Identity\Tenancy\Application\Query\ListRolesQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListRolesQueryHandler;
use GardenManager\Identity\Tenancy\Application\View\RolesView;
use GardenManager\Identity\Tenancy\Application\View\RoleView;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryGroupRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryMembershipRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryRoleRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ListRolesQueryHandler::class)]
#[CoversClass(ListRolesQuery::class)]
#[CoversClass(IdPage::class)]
final class ListRolesQueryHandlerTest extends TestCase
{
    private InMemoryRoleRepository $roles;
    private Tenant $tenant;

    protected function setUp(): void
    {
        $this->roles = new InMemoryRoleRepository();
        $this->tenant = self::tenant();
    }

    public function testATenantWithoutRolesGetsAnEmptyPage(): void
    {
        $this->add(self::tenant(), 'Elsewhere');

        self::assertEquals(new RolesView([], null, null), $this->page());
    }

    public function testTheNextAndPreviousPagesListEveryRoleOfTheTenantOnceInOrder(): void
    {
        $this->add(self::tenant(), 'Elsewhere');
        foreach (['A', 'B', 'C', 'D', 'E'] as $name) {
            $this->add($this->tenant, $name);
        }

        $first = $this->page();
        self::assertSame([['A', 'B'], null], [self::names($first), $first->previousBefore]);
        $second = $this->page(after: $first->nextAfter);
        self::assertSame(['C', 'D'], self::names($second));
        $third = $this->page(after: $second->nextAfter);
        self::assertSame([['E'], null], [self::names($third), $third->nextAfter]);

        $back = $this->page(before: $third->previousBefore);
        self::assertSame(['C', 'D'], self::names($back));
        self::assertEquals([$second->nextAfter, $second->previousBefore], [$back->nextAfter, $back->previousBefore]);
        self::assertEquals($first, $this->page(before: $back->previousBefore));
    }

    public function testAPageBeyondTheEndsIsEmpty(): void
    {
        $role = $this->add($this->tenant, 'A');

        self::assertEquals(new RolesView([], null, null), $this->page(after: $role->id()));
        self::assertEquals(new RolesView([], null, null), $this->page(before: $role->id()));
    }

    public function testAPageStartsAfterARoleOrEndsBeforeOne(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->page(new Ulid(), new Ulid());
    }

    private function page(?Ulid $after = null, ?Ulid $before = null): RolesView
    {
        return new ListRolesQueryHandler($this->roles, new InMemoryMembershipRepository(), new InMemoryGroupRepository(), 2)(new ListRolesQuery(Principal::user(Uuid::v4()), $this->tenant->tenantId(), $after, $before));
    }

    private function add(Tenant $tenant, string $name): Role
    {
        $role = Role::custom($tenant, Role::newId(), $name, [], new DateTimeImmutable('2026-12-22 09:00:00+00:00'));
        $this->roles->add($role);

        return $role;
    }

    /**
     * @return list<string|null>
     */
    private static function names(RolesView $page): array
    {
        return array_map(static fn(RoleView $role): ?string => $role->name, $page->items);
    }

    private static function tenant(): Tenant
    {
        $now = new DateTimeImmutable('2026-12-22 09:00:00+00:00');

        return Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $now), 'North plots', $now);
    }
}
