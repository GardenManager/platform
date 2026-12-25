<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\TenantMembers;
use GardenManager\Identity\Tenancy\Application\UserProfiles;
use GardenManager\Identity\Tenancy\Application\View\TenantMembersView;
use GardenManager\Identity\Tenancy\Application\View\TenantMemberView;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryMembershipRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use GardenManager\Identity\Tests\Fixture\User\InMemoryUserRepository;
use GardenManager\Identity\Tests\Fixture\User\UserQueries;
use GardenManager\Identity\User\Application\Query\ListUserProfilesQueryHandler;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(TenantMembers::class)]
#[CoversClass(UserProfiles::class)]
#[CoversClass(ListUserProfilesQueryHandler::class)]
final class TenantMembersTest extends TestCase
{
    private InMemoryMembershipRepository $memberships;
    private InMemoryUserRepository $users;
    private Tenant $tenant;

    protected function setUp(): void
    {
        $this->memberships = new InMemoryMembershipRepository();
        $this->users = new InMemoryUserRepository();
        $this->tenant = self::tenant();
    }

    public function testATenantWithoutMembersGetsAnEmptyPage(): void
    {
        $this->addMember('Elsewhere', self::tenant());

        self::assertEquals(new TenantMembersView([], null, null), $this->page());
    }

    public function testThePagesListEveryMemberOnceInOrderWithTheirProfile(): void
    {
        foreach (['Zoe', null, 'Bea'] as $name) {
            $this->addMember($name);
        }

        $first = $this->page();
        self::assertSame([['Zoe', 'Zoe@example.com', 'member'], [null, null, 'member']], self::shown($first));
        self::assertNull($first->previousBefore);
        $second = $this->page($first);
        self::assertSame([['Bea', 'Bea@example.com', 'member']], self::shown($second));
        self::assertNull($second->nextAfter);
        self::assertNotNull($second->previousBefore);
        self::assertEquals($first, $this->members()->page(Principal::user(Uuid::v4()), $this->tenant->tenantId(), null, $second->previousBefore));
    }

    private function page(?TenantMembersView $previous = null): TenantMembersView
    {
        return $this->members()->page(Principal::user(Uuid::v4()), $this->tenant->tenantId(), $previous?->nextAfter, null);
    }

    private function members(): TenantMembers
    {
        return new TenantMembers($this->memberships, new UserProfiles(UserQueries::of($this->users)), 2);
    }

    private function addMember(?string $name, ?Tenant $tenant = null): void
    {
        $user = Uuid::v4();
        if (null !== $name) {
            $this->users->provision($user, $name, $name . '@example.com');
        }
        $this->memberships->add(Membership::member($tenant ?? $this->tenant, Membership::newId(), $user, new DateTimeImmutable('2026-12-23 09:00:00+00:00')));
    }

    /**
     * @return list<array{string|null, string|null, string}>
     */
    private static function shown(TenantMembersView $page): array
    {
        return array_map(static fn(TenantMemberView $member): array => [$member->displayName, $member->email, $member->role], $page->items);
    }

    private static function tenant(): Tenant
    {
        $now = new DateTimeImmutable('2026-12-23 09:00:00+00:00');

        return Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $now), 'North plots', $now);
    }
}
