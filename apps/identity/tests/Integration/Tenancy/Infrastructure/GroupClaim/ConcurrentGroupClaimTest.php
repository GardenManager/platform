<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\GroupClaim;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\Command\SyncClaimedGroupsCommandHandler;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\ConcurrentCallers;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\FollowsGroupClaim;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * A login with the group claim and another request at the same time, each in a process of its own: a lock of the table
 * that both lock holds them until this test releases them.
 */
#[CoversClass(SyncClaimedGroupsCommandHandler::class)]
final class ConcurrentGroupClaimTest extends WebTestCase
{
    use ApiRequests;
    use ConcurrentCallers;
    use FollowsGroupClaim;
    use RecordsSpans;

    private const string SESSION = '/v1/me/session';
    private const string WITH_THE_VALUE = '{"groups":["plots-prune"]}';

    private KernelBrowser $client;
    private string $ownerSubject;
    private string $subject;
    private Uuid $member;
    private Ulid $tenant;
    private Ulid $group;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        [$this->ownerSubject, $this->subject] = [Uuid::v4()->toRfc4122(), Uuid::v4()->toRfc4122()];
        $this->member = AuthorizationTuples::principalOf(StubOidcProvider::accessToken($this->subject));
        $this->tenant = StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf(StubOidcProvider::accessToken($this->ownerSubject)));
        StoredTenants::addMember(self::getContainer(), $this->tenant, $this->member);
        $this->group = StoredTenants::addGroup(self::getContainer(), $this->tenant, 'Pruners');
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);
    }

    public function testTwoLoginsAtTheSameTimeJoinTheGroupOnce(): void
    {
        $this->raceALoginWith('POST', self::SESSION, 200, self::WITH_THE_VALUE, 'tenant_group', $this->subject);

        self::assertSame([$this->member->toRfc4122() => 'claim'], TenancyRows::originsOf($this->group));
        self::assertSame([[1, 2]], $this->counts());
        self::assertCount(2, TenancyRows::eventsOfService('identity', $this->tenant));
    }

    public function testTwoLoginsWithoutTheValueLeaveTheGroupOnce(): void
    {
        $this->joinByClaim();

        $this->raceALoginWith('POST', self::SESSION, 200, '{}', 'tenant_group', $this->subject);

        self::assertSame([], TenancyRows::originsOf($this->group));
        self::assertSame([[0, 3]], $this->counts());
    }

    public function testAMemberWhomTheOwnerAddsDuringTheLoginIsOneAddedByHand(): void
    {
        $this->raceALoginWith('PUT', $this->memberOfTheGroup(), 204, self::WITH_THE_VALUE, 'tenant_group');

        self::assertSame([$this->member->toRfc4122() => 'manual'], TenancyRows::originsOf($this->group));
        self::assertSame([[1, 2]], $this->counts());
    }

    public function testAMemberWhomTheOwnerAddsDuringALoginWithoutTheValueStays(): void
    {
        $this->joinByClaim();

        $this->raceALoginWith('PUT', $this->memberOfTheGroup(), 204, '{}', 'tenant_group');

        self::assertSame([$this->member->toRfc4122() => 'manual'], TenancyRows::originsOf($this->group));
        self::assertSame(1, $this->counts()[0][0] ?? null);
        self::assertContains(sprintf('group:%s/%s#member@user:%s', $this->tenant, $this->group, $this->member->toRfc4122()), $this->tuples());
    }

    public function testAUserWhoIsRemovedFromTheTenantDuringTheLoginIsInNoGroup(): void
    {
        $this->raceALoginWith('DELETE', sprintf('/v1/tenants/%s/members/%s', $this->tenant, $this->member->toRfc4122()), 204, self::WITH_THE_VALUE, 'membership');

        self::assertSame([], TenancyRows::originsOf($this->group));
        self::assertCount(1, TenancyRows::membershipsOf($this->tenant->toRfc4122()));
        self::assertSame([], array_filter($this->tuples(), static fn(string $tuple): bool => str_contains($tuple, '#member@')));
    }

    public function testAGroupThatIsDeletedDuringTheLoginTakesItsMemberWithIt(): void
    {
        $this->raceALoginWith('DELETE', sprintf('/v1/tenants/%s/groups/%s?confirm=true', $this->tenant, $this->group), 204, self::WITH_THE_VALUE, 'tenant_group');

        self::assertSame([], TenancyRows::groupsOf($this->tenant));
        self::assertSame([], $this->tuples());
    }

    /**
     * Sends the login of the member with $claims and the other request, as the owner unless $subject says otherwise,
     * once both wait for the lock of the table.
     */
    private function raceALoginWith(string $method, string $path, int $status, string $claims, string $table, ?string $subject = null): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(TenantTransaction::class, $transaction);

        $answers = self::race(
            $connection,
            $transaction,
            static fn(Connection $connection): int|string => $connection->executeStatement(sprintf('LOCK TABLE %s IN EXCLUSIVE MODE', $table)),
            [self::SESSION, $path],
            [$this->subject, $subject ?? $this->ownerSubject],
            [$claims],
            method: ['POST', $method],
        );

        self::assertSame([200, $status], array_column($answers, 'status'), implode("\n", array_column($answers, 'output')));
    }

    private function joinByClaim(): void
    {
        self::startSession($this->client, StubOidcProvider::accessToken($this->subject, ['groups' => ['plots-prune']]));
        self::assertSame([$this->member->toRfc4122() => 'claim'], TenancyRows::originsOf($this->group));
    }

    private function memberOfTheGroup(): string
    {
        return sprintf('/v1/tenants/%s/groups/%s/members/%s', $this->tenant, $this->group, $this->member->toRfc4122());
    }

    /**
     * @return list<array{int, int}> the number of the members and the version of each group of the tenant
     */
    private function counts(): array
    {
        return array_map(static fn(array $row): array => [$row['member_count'], $row['version']], TenancyRows::groupsOf($this->tenant));
    }

    /**
     * @return list<string>
     */
    private function tuples(): array
    {
        return TupleReads::of(self::getContainer(), sprintf('group:%s/%s', $this->tenant, $this->group));
    }
}
