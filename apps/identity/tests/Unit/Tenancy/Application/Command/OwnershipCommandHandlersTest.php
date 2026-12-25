<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Command;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Command\DemoteOwnerCommand;
use GardenManager\Identity\Tenancy\Application\Command\DemoteOwnerCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\PromoteMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\PromoteMemberCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\TransferOwnershipCommand;
use GardenManager\Identity\Tenancy\Application\Command\TransferOwnershipCommandHandler;
use GardenManager\Identity\Tenancy\Application\OwnershipChange;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Exception\AlreadyOwner;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\OwnershipChangeNotAllowed;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantLastOwner;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantOwnerNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantOwnersFull;
use GardenManager\Identity\Tenancy\Domain\Policy\LastOwnerPolicy;
use GardenManager\Identity\Tenancy\Domain\Policy\OwnershipPolicy;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryMembershipRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationAdminRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryTenantRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedPermissionAudit;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyAccess;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyEvents;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Uid\Uuid;
use Throwable;

#[CoversClass(PromoteMemberCommandHandler::class)]
#[CoversClass(DemoteOwnerCommandHandler::class)]
#[CoversClass(TransferOwnershipCommandHandler::class)]
#[CoversClass(OwnershipChange::class)]
final class OwnershipCommandHandlersTest extends TestCase
{
    private DateTimeImmutable $now;
    private InMemoryTenantRepository $tenants;
    private InMemoryMembershipRepository $memberships;
    private RecordedTenancyEvents $events;
    private RecordedPermissionAudit $audit;
    private RecordedTenancyAccess $access;
    private Tenant $tenant;
    private Membership $owner;
    private Membership $member;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-23 22:00:00+00:00');
        $this->tenants = new InMemoryTenantRepository();
        $this->memberships = new InMemoryMembershipRepository();
        $this->events = new RecordedTenancyEvents();
        $this->audit = new RecordedPermissionAudit();
        $this->access = new RecordedTenancyAccess();
        $this->tenant = Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Parks', $this->now), 'North plots', $this->now);
        $this->tenants->add($this->tenant);
        $this->owner = $this->addOwner();
        $this->member = Membership::member($this->tenant, Membership::newId(), Uuid::v4(), $this->now);
        $this->memberships->add($this->member);
    }

    public function testAPromotionReportsRecordsAndGrantsTheOwnerAndARepeatedOneOnlyWritesTheAccessAgain(): void
    {
        $this->promote($this->owner, $this->member->userId());

        $owner = $this->tuple('owner', $this->member);
        self::assertSame([['membership.changed', (string) $this->member->id()]], $this->events->recorded());
        self::assertSame([['grant', $owner]], $this->audit->recorded());
        self::assertSame([[$owner], []], [$this->access->granted(), $this->access->revoked()]);

        $this->promote($this->owner, $this->member->userId());

        self::assertSame([1, 1, 2], [count($this->events->recorded()), count($this->audit->recorded()), $this->member->version()]);
        self::assertSame([$owner, $owner], $this->access->granted());
    }

    public function testADemotionReportsRecordsAndRevokesTheOwner(): void
    {
        $coOwner = $this->addOwner();

        $this->demote($this->owner, $coOwner->userId());

        $owner = $this->tuple('owner', $coOwner);
        self::assertSame([['membership.changed', (string) $coOwner->id()]], $this->events->recorded());
        self::assertSame([['revoke', $owner]], $this->audit->recorded());
        self::assertSame([[], [$owner]], [$this->access->granted(), $this->access->revoked()]);
    }

    public function testATransferMovesTheOwnershipOfTheLastOwnerAlsoInATenantWithTheMostOwners(): void
    {
        $this->transfer($this->owner, $this->owner->userId(), $this->member->userId());

        self::assertSame([$this->member], $this->memberships->ownersOfTenant($this->tenant->tenantId()));
        self::assertSame([['membership.changed', (string) $this->member->id()], ['membership.changed', (string) $this->owner->id()]], $this->events->recorded());
        self::assertSame([['grant', $this->tuple('owner', $this->member)], ['revoke', $this->tuple('owner', $this->owner)]], $this->audit->recorded());

        for ($owners = 1; $owners < Membership::MAX_OWNERS; ++$owners) {
            $this->addOwner();
        }
        $this->transfer($this->member, $this->member->userId(), $this->owner->userId());
        self::assertCount(Membership::MAX_OWNERS, $this->memberships->ownersOfTenant($this->tenant->tenantId()));
    }

    public function testATenantTakesNoMoreOwnersThanTheLimitAndAnOwnerIsPromotedAgainAtIt(): void
    {
        for ($owners = 1; $owners < Membership::MAX_OWNERS; ++$owners) {
            $this->addOwner();
        }

        $this->assertRefused(TenantOwnersFull::class, fn() => $this->promote($this->owner, $this->member->userId()));
        $this->promote($this->owner, $this->owner->userId());
    }

    public function testWhatCannotChangeIsRefusedAndChangesNothing(): void
    {
        $stranger = Uuid::v4();
        [$owner, $member] = [$this->owner->userId(), $this->member->userId()];

        $this->assertRefused(OwnershipChangeNotAllowed::class, fn() => $this->promote($this->member, $member));
        $this->assertRefused(OwnershipChangeNotAllowed::class, fn() => $this->demote($this->member, $owner));
        $this->assertRefused(OwnershipChangeNotAllowed::class, fn() => $this->transfer($this->member, $owner, $member));
        $this->assertRefused(MembershipNotFound::class, fn() => $this->promote($this->owner, $stranger));
        $this->assertRefused(MembershipNotFound::class, fn() => $this->demote($this->owner, $stranger));
        $this->assertRefused(MembershipNotFound::class, fn() => $this->transfer($this->owner, $owner, $stranger));
        $this->assertRefused(MembershipNotFound::class, fn() => $this->transfer($this->owner, $stranger, $member));
        $this->assertRefused(TenantOwnerNotFound::class, fn() => $this->demote($this->owner, $member));
        $this->assertRefused(TenantOwnerNotFound::class, fn() => $this->transfer($this->owner, $member, $member));
        $this->assertRefused(AlreadyOwner::class, fn() => $this->transfer($this->owner, $owner, $owner));
        $this->assertRefused(TenantLastOwner::class, fn() => $this->demote($this->owner, $owner));
    }

    public function testEachCommandNeedsToManageTheTenantWithAnAnswerOfTheDatastore(): void
    {
        foreach ([PromoteMemberCommand::class, DemoteOwnerCommand::class, TransferOwnershipCommand::class] as $command) {
            $attributes = new ReflectionClass($command)->getAttributes(RequiresPermission::class);

            self::assertCount(1, $attributes);
            $permission = $attributes[0]->newInstance();
            self::assertSame(['can_manage_tenant', true], [$permission->permission, $permission->accessChange]);
        }
    }

    /**
     * @param class-string<Throwable> $refusal
     * @param callable(): void        $command
     */
    private function assertRefused(string $refusal, callable $command): void
    {
        $before = [$this->owner->role(), $this->member->role(), $this->events->recorded(), $this->audit->recorded(), $this->access->granted(), $this->access->revoked()];
        try {
            $command();
            self::fail(sprintf('No %s.', $refusal));
        } catch (Throwable $exception) {
            self::assertInstanceOf($refusal, $exception);
        }
        self::assertSame($before, [$this->owner->role(), $this->member->role(), $this->events->recorded(), $this->audit->recorded(), $this->access->granted(), $this->access->revoked()]);
    }

    private function addOwner(): Membership
    {
        $owner = Membership::owner($this->tenant, Membership::newId(), Uuid::v4(), $this->now);
        $this->memberships->add($owner);

        return $owner;
    }

    private function tuple(string $relation, Membership $membership): string
    {
        return sprintf('tenant:%s#%s@user:%s', $this->tenant->tenantId(), $relation, $membership->userId()->toRfc4122());
    }

    private function promote(Membership $actor, Uuid $userId): void
    {
        new PromoteMemberCommandHandler($this->tenants, $this->policy(), $this->memberships, $this->change())(new PromoteMemberCommand(Principal::user($actor->userId()), $this->tenant->tenantId(), $userId));
    }

    private function demote(Membership $actor, Uuid $userId): void
    {
        new DemoteOwnerCommandHandler($this->tenants, $this->policy(), new LastOwnerPolicy($this->memberships), $this->change())(new DemoteOwnerCommand(Principal::user($actor->userId()), $this->tenant->tenantId(), $userId));
    }

    private function transfer(Membership $actor, Uuid $from, Uuid $to): void
    {
        new TransferOwnershipCommandHandler($this->tenants, $this->policy(), $this->memberships, $this->change())(new TransferOwnershipCommand(Principal::user($actor->userId()), $this->tenant->tenantId(), $from, $to));
    }

    private function policy(): OwnershipPolicy
    {
        return new OwnershipPolicy($this->memberships, new InMemoryOrganizationAdminRepository());
    }

    private function change(): OwnershipChange
    {
        return new OwnershipChange($this->events, $this->audit, $this->access);
    }
}
