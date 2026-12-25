<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Domain\Policy;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantLastOwner;
use GardenManager\Identity\Tenancy\Domain\Policy\LastOwnerPolicy;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryMembershipRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(LastOwnerPolicy::class)]
final class LastOwnerPolicyTest extends TestCase
{
    private InMemoryMembershipRepository $memberships;
    private Tenant $tenant;
    private Membership $owner;

    protected function setUp(): void
    {
        $now = new DateTimeImmutable('2026-12-21 09:00:00+00:00');
        $this->memberships = new InMemoryMembershipRepository();
        $this->tenant = Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $now), 'North plots', $now);
        $this->owner = Membership::owner($this->tenant, Membership::newId(), Uuid::v4(), $now);
        $this->memberships->add($this->owner);
        $this->memberships->add(Membership::owner(Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Hillside', $now), 'Hill plots', $now), Membership::newId(), Uuid::v4(), $now));
    }

    public function testAnOwnerMayLeaveWhileAnotherOwnerOfTheTenantRemains(): void
    {
        $this->memberships->add(Membership::owner($this->tenant, Membership::newId(), Uuid::v4(), new DateTimeImmutable()));

        self::assertSame($this->owner, new LastOwnerPolicy($this->memberships)->lockForRemovalOrDemotion($this->tenant->tenantId(), $this->owner->userId()));
    }

    public function testTheLastOwnerOfTheTenantMayNotLeaveThoughOtherTenantsHaveOwners(): void
    {
        $this->expectException(TenantLastOwner::class);
        $this->expectExceptionMessageIsOrContains(sprintf('The membership %s is the last owner of tenant %s; another owner has to remain.', $this->owner->id(), $this->tenant->tenantId()));

        new LastOwnerPolicy($this->memberships)->lockForRemovalOrDemotion($this->tenant->tenantId(), $this->owner->userId());
    }

    public function testAMemberMayLeaveTheLastOwnerBehind(): void
    {
        $member = Membership::member($this->tenant, Membership::newId(), Uuid::v4(), new DateTimeImmutable());
        $this->memberships->add($member);

        self::assertSame($member, new LastOwnerPolicy($this->memberships)->lockForRemovalOrDemotion($this->tenant->tenantId(), $member->userId()));
    }

    public function testAUserWithoutAMembershipOfTheTenantIsNotFound(): void
    {
        $this->expectException(MembershipNotFound::class);

        new LastOwnerPolicy($this->memberships)->lockForRemovalOrDemotion($this->tenant->tenantId(), Uuid::v4());
    }
}
