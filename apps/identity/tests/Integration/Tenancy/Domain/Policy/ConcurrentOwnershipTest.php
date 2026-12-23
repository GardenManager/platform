<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Domain\Policy;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\Command\DemoteOwnerCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\LeaveTenantCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\PromoteMemberCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\RemoveMemberCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\TransferOwnershipCommandHandler;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Policy\LastOwnerPolicy;
use GardenManager\Identity\Tenancy\Domain\Policy\OwnershipPolicy;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ConcurrentCallers;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Persistence\TenantTransaction;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Two requests change the owners of a tenant at the same time, each in a process of its own: a lock of the row of the
 * tenant, which every change of its members takes first, holds both until this test releases them. Each passed the check
 * of its permission before.
 */
#[CoversClass(OwnershipPolicy::class)]
#[CoversClass(LastOwnerPolicy::class)]
#[CoversClass(PromoteMemberCommandHandler::class)]
#[CoversClass(DemoteOwnerCommandHandler::class)]
#[CoversClass(TransferOwnershipCommandHandler::class)]
#[CoversClass(RemoveMemberCommandHandler::class)]
#[CoversClass(LeaveTenantCommandHandler::class)]
final class ConcurrentOwnershipTest extends KernelTestCase
{
    use ConcurrentCallers;
    use SelfSignUp;

    private string $first;
    private string $second;
    private Uuid $firstOwner;
    private Uuid $secondOwner;
    private Ulid $tenant;

    protected function setUp(): void
    {
        [$this->first, $this->second] = [Uuid::v4()->toRfc4122(), Uuid::v4()->toRfc4122()];
        [$this->firstOwner, $this->secondOwner] = [self::principalIdOf($this->first), self::principalIdOf($this->second)];
        $this->tenant = StoredTenants::create(self::getContainer(), owner: $this->firstOwner);
        StoredTenants::addOwner(self::getContainer(), $this->tenant, $this->secondOwner);
    }

    public function testOfTwoOwnersWhoDemoteEachOtherOneStaysAnOwner(): void
    {
        $results = $this->changes(['DELETE', $this->owner($this->secondOwner), $this->first], ['DELETE', $this->owner($this->firstOwner), $this->second]);

        self::assertEqualsCanonicalizing([204, 'ownership-change-not-allowed'], $results);
        $this->assertOwners(204 === $results[0] ? $this->firstOwner : $this->secondOwner);
    }

    public function testOfTwoOwnersWhoDemoteThemselvesOneStaysAnOwner(): void
    {
        $results = $this->changes(['DELETE', $this->owner($this->firstOwner), $this->first], ['DELETE', $this->owner($this->secondOwner), $this->second]);

        self::assertEqualsCanonicalizing([204, 'tenant-last-owner'], $results);
        $this->assertOwners(204 === $results[0] ? $this->secondOwner : $this->firstOwner);
    }

    public function testADemotionAndTheRemovalOfTheOtherOwnerLeaveAnOwner(): void
    {
        $results = $this->changes(['DELETE', $this->owner($this->firstOwner), $this->first], ['DELETE', $this->member($this->secondOwner), $this->second]);

        self::assertEqualsCanonicalizing([204, 'tenant-last-owner'], $results);
        $this->assertOwners(204 === $results[0] ? $this->secondOwner : $this->firstOwner);
    }

    public function testWhoManagesTheMembersRemovesNoMemberWhoBecameAnOwnerMeanwhile(): void
    {
        $manager = Uuid::v4()->toRfc4122();
        $managerId = self::principalIdOf($manager);
        $member = self::principalIdOf(Uuid::v4()->toRfc4122());
        StoredTenants::addMember(self::getContainer(), $this->tenant, $managerId);
        StoredTenants::addMember(self::getContainer(), $this->tenant, $member);
        $this->letManageMembers($managerId);

        $results = $this->changes(['PUT', $this->owner($member), $this->first], ['DELETE', $this->member($member), $manager]);

        self::assertContains($results, [[204, 'owner-removal-not-allowed'], ['membership-not-found', 204]]);
        $stays = 204 === $results[0];
        $this->assertOwners(...[$this->firstOwner, $this->secondOwner, ...($stays ? [$member] : [])]);
        self::assertSame($stays, TupleReads::holds(self::getContainer(), 'user:' . $member->toRfc4122(), 'can_view_tenant', 'tenant:' . $this->tenant));
    }

    public function testAMemberWhoLeavesWhileTheyBecomeAnOwnerIsGoneWithBothTuples(): void
    {
        $subject = Uuid::v4()->toRfc4122();
        $member = self::principalIdOf($subject);
        StoredTenants::addMember(self::getContainer(), $this->tenant, $member);

        $results = $this->changes(['PUT', $this->owner($member), $this->first], ['DELETE', '/v1/me/tenants/' . $this->tenant, $subject]);

        self::assertContains($results, [[204, 204], ['membership-not-found', 204]]);
        $this->assertOwners($this->firstOwner, $this->secondOwner);
        self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . $member->toRfc4122(), 'can_view_tenant', 'tenant:' . $this->tenant));
    }

    public function testAMemberWhoLeavesWhileSomebodyRemovesThemIsGoneOnce(): void
    {
        $subject = Uuid::v4()->toRfc4122();
        $member = self::principalIdOf($subject);
        StoredTenants::addMember(self::getContainer(), $this->tenant, $member);

        $results = $this->changes(['DELETE', $this->member($member), $this->first], ['DELETE', '/v1/me/tenants/' . $this->tenant, $subject]);

        self::assertEqualsCanonicalizing([204, 'membership-not-found'], $results);
        $events = [...TenancyRows::eventsOf($this->firstOwner, 'identity.events.v1'), ...TenancyRows::eventsOf($member, 'identity.events.v1')];
        self::assertSame(['identity.membership.revoked.v1'], array_column($events, 'type'));
        self::assertStringContainsString(204 === $results[1] ? '"reason":"left"' : '"reason":"removed"', $events[0]['payload'] ?? '');
        self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . $member->toRfc4122(), 'can_view_tenant', 'tenant:' . $this->tenant));
    }

    public function testTwoPromotionsOfOneMemberMakeOneOwnerWithOneEvent(): void
    {
        $member = self::principalIdOf(Uuid::v4()->toRfc4122());
        StoredTenants::addMember(self::getContainer(), $this->tenant, $member);

        self::assertSame([204, 204], $this->changes(['PUT', $this->owner($member), $this->first], ['PUT', $this->owner($member), $this->second]));

        $this->assertOwners($this->firstOwner, $this->secondOwner, $member);
        $events = [...TenancyRows::eventsOf($this->firstOwner, 'identity.events.v1'), ...TenancyRows::eventsOf($this->secondOwner, 'identity.events.v1')];
        self::assertSame(['identity.membership.changed.v1'], array_column($events, 'type'));
    }

    public function testTwoPromotionsDoNotPassTheLimit(): void
    {
        for ($owners = 2; $owners < Membership::MAX_OWNERS - 1; ++$owners) {
            StoredTenants::addOwner(self::getContainer(), $this->tenant, self::principalIdOf(Uuid::v4()->toRfc4122()));
        }
        $members = [self::principalIdOf(Uuid::v4()->toRfc4122()), self::principalIdOf(Uuid::v4()->toRfc4122())];
        foreach ($members as $member) {
            StoredTenants::addMember(self::getContainer(), $this->tenant, $member);
        }

        $results = $this->changes(['PUT', $this->owner($members[0]), $this->first], ['PUT', $this->owner($members[1]), $this->second]);

        self::assertEqualsCanonicalizing([204, 'tenant-owners-full'], $results);
        self::assertCount(Membership::MAX_OWNERS, $this->owners());
    }

    public function testAnOwnerWhoIsDemotedWhileTheirTransferWaitsHandsNothingOver(): void
    {
        $member = self::principalIdOf(Uuid::v4()->toRfc4122());
        StoredTenants::addMember(self::getContainer(), $this->tenant, $member);
        $transfer = json_encode(['fromUserId' => $this->secondOwner->toRfc4122(), 'toUserId' => $member->toRfc4122()], JSON_THROW_ON_ERROR);

        $results = $this->changes(['DELETE', $this->owner($this->secondOwner), $this->first], ['POST', sprintf('/v1/tenants/%s/transfer-ownership', $this->tenant), $this->second, $transfer]);

        self::assertContains($results, [[204, 'ownership-change-not-allowed'], ['tenant-owner-not-found', 204]]);
        $this->assertOwners(...[$this->firstOwner, ...(204 === $results[1] ? [$member] : [])]);
    }

    /**
     * @param array{string, string, string, 3?: string} ...$requests the method, the path, the subject of the caller and the body
     *
     * @return array{mixed, mixed} the type of the problem that each request answered, else its status
     */
    private function changes(array ...$requests): array
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        $requests = array_values($requests);
        self::assertNotSame([], $requests);

        $answers = self::race(
            $connection,
            $transaction,
            static fn(Connection $connection): int|string => $connection->executeStatement('LOCK TABLE tenant IN EXCLUSIVE MODE'),
            array_column($requests, 1),
            array_column($requests, 2),
            ['{}'],
            array_map(static fn(array $request): string => $request[3] ?? '{}', $requests),
            array_column($requests, 0),
        );

        $results = array_map(static fn(array $answer): mixed => $answer['body']['type'] ?? $answer['status'], $answers);

        return [$results[0] ?? null, $results[1] ?? null];
    }

    private function owner(Uuid $user): string
    {
        return sprintf('/v1/tenants/%s/owners/%s', $this->tenant, $user->toRfc4122());
    }

    private function member(Uuid $user): string
    {
        return sprintf('/v1/tenants/%s/members/%s', $this->tenant, $user->toRfc4122());
    }

    private function letManageMembers(Uuid $user): void
    {
        $role = StoredTenants::addRole(self::getContainer(), $this->tenant, 'Greeters', [RolePermission::ManageMembers]);
        StoredTenants::assignRole(self::getContainer(), $this->tenant, $role, $user);
        AuthorizationTuples::assignee(self::getContainer(), $this->tenant, $role, $user);
        AuthorizationTuples::rolePermission(self::getContainer(), $this->tenant, $role, RolePermission::ManageMembers);
    }

    /**
     * @phpstan-impure
     *
     * @return list<string>
     */
    private function owners(): array
    {
        return array_column(array_filter(TenancyRows::membershipsOf($this->tenant->toRfc4122()), static fn(array $membership): bool => 'owner' === $membership['role']), 'user_id');
    }

    /**
     * The owners by their rows and, one tuple each, in OpenFGA.
     */
    private function assertOwners(Uuid ...$owners): void
    {
        $expected = array_map(static fn(Uuid $owner): string => $owner->toRfc4122(), array_values($owners));
        self::assertEqualsCanonicalizing($expected, $this->owners());
        $prefix = sprintf('tenant:%s#owner@user:', $this->tenant);
        $tuples = array_filter(TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant), static fn(string $tuple): bool => str_starts_with($tuple, $prefix));
        self::assertEqualsCanonicalizing($expected, array_map(static fn(string $tuple): string => substr($tuple, strlen($prefix)), array_values($tuples)));
    }
}
