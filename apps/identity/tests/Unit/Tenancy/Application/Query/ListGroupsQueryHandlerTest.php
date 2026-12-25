<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Query;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\IdPage;
use GardenManager\Identity\Tenancy\Application\Query\ListGroupsQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListGroupsQueryHandler;
use GardenManager\Identity\Tenancy\Application\TenantGroups;
use GardenManager\Identity\Tenancy\Application\View\GroupsView;
use GardenManager\Identity\Tenancy\Application\View\GroupView;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryGroupRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ListGroupsQueryHandler::class)]
#[CoversClass(ListGroupsQuery::class)]
#[CoversClass(IdPage::class)]
final class ListGroupsQueryHandlerTest extends TestCase
{
    private InMemoryGroupRepository $groups;
    private Tenant $tenant;

    protected function setUp(): void
    {
        $this->groups = new InMemoryGroupRepository();
        $this->tenant = self::tenant();
    }

    public function testATenantWithoutGroupsGetsAnEmptyPage(): void
    {
        $this->add(self::tenant(), 'Elsewhere');

        self::assertEquals(new GroupsView([], null, null), $this->page());
    }

    public function testTheNextAndPreviousPagesListEveryGroupOfTheTenantOnceInOrder(): void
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
        $group = $this->add($this->tenant, 'A');

        self::assertEquals(new GroupsView([], null, null), $this->page(after: $group->id()));
        self::assertEquals(new GroupsView([], null, null), $this->page(before: $group->id()));
    }

    public function testAPageStartsAfterAGroupOrEndsBeforeOne(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->page(new Ulid(), new Ulid());
    }

    private function page(?Ulid $after = null, ?Ulid $before = null): GroupsView
    {
        return new ListGroupsQueryHandler(new TenantGroups($this->groups, 2))(new ListGroupsQuery(Principal::user(Uuid::v4()), $this->tenant->tenantId(), $after, $before));
    }

    private function add(Tenant $tenant, string $name): Group
    {
        $group = Group::create($tenant, Group::newId(), $name, '', new DateTimeImmutable('2026-12-22 09:00:00+00:00'));
        $this->groups->add($group);

        return $group;
    }

    /**
     * @return list<string>
     */
    private static function names(GroupsView $page): array
    {
        return array_map(static fn(GroupView $group): string => $group->name, $page->items);
    }

    private static function tenant(): Tenant
    {
        $now = new DateTimeImmutable('2026-12-22 09:00:00+00:00');

        return Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $now), 'North plots', $now);
    }
}
