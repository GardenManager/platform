<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\GroupClaim;

use GardenManager\Identity\Tenancy\Application\Command\SyncClaimedGroupsCommandHandler;
use GardenManager\Identity\Tenancy\Application\Query\ListMembershipTenantsQueryHandler;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\Tenancy\Infrastructure\GroupClaim\ClaimedGroups;
use GardenManager\Identity\Tenancy\Infrastructure\GroupClaim\FollowGroupClaimAtLogin;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxTenancyEvents;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\FollowsGroupClaim;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Audit\AccessAuditEmitter;
use GardenManager\Platform\Authz\Testing\RecordingHttpClient;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The groups of a member who logs in, or accepts an invitation, with the claim `groups`, against the OpenFGA and the
 * database of the test run.
 */
#[CoversClass(ClaimedGroups::class)]
#[CoversClass(FollowGroupClaimAtLogin::class)]
#[CoversClass(SyncClaimedGroupsCommandHandler::class)]
#[CoversClass(ListMembershipTenantsQueryHandler::class)]
final class GroupClaimApiTest extends WebTestCase
{
    use ApiRequests;
    use FollowsGroupClaim;
    use RecordsSpans;

    private KernelBrowser $client;
    private string $ownerToken;
    private Uuid $owner;
    private string $subject;
    private Uuid $member;
    private Ulid $tenant;
    private Ulid $group;

    protected function setUp(): void
    {
        CapturedLog::clear();
        $this->client = self::createClient();
        $this->ownerToken = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Alex Gardener']);
        $this->owner = AuthorizationTuples::principalOf($this->ownerToken);
        $this->subject = Uuid::v4()->toRfc4122();
        $this->member = AuthorizationTuples::principalOf(StubOidcProvider::accessToken($this->subject));
        $this->tenant = StoredTenants::create(self::getContainer(), owner: $this->owner);
        StoredTenants::addMember(self::getContainer(), $this->tenant, $this->member);
        $this->group = StoredTenants::addGroup(self::getContainer(), $this->tenant, 'Pruners');
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testWithTheFeatureOffALoginWithTheClaimChangesNothing(): void
    {
        self::groupClaim('false', json_encode([['value' => 'plots-prune', 'tenant' => (string) $this->tenant, 'group' => (string) $this->group]], JSON_THROW_ON_ERROR));
        $this->login(['groups' => ['plots-prune']]);
        $rows = TenancyRows::everything();

        $this->renew(['groups' => ['plots-prune']]);

        self::assertSame($rows, TenancyRows::everything());
        self::assertSame([], TenancyRows::originsOf($this->group));
    }

    public function testALoginWithTheValueJoinsTheGroupAndOneWithoutItLeaves(): void
    {
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);

        $this->login(['groups' => ['other', 'plots-prune']]);

        self::assertSame([$this->member->toRfc4122() => 'claim'], TenancyRows::originsOf($this->group));
        self::assertTrue($this->holdsTheGroup());

        $this->login(['groups' => ['other']]);

        self::assertSame([], TenancyRows::originsOf($this->group));
        self::assertFalse($this->holdsTheGroup());
        self::assertSame([[0, 3]], array_map(static fn(array $row): array => [$row['member_count'], $row['version']], TenancyRows::groupsOf($this->tenant)));
    }

    public function testTheRenewalAfterARefreshFollowsTheClaimAsALoginDoes(): void
    {
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);
        $this->login([]);

        $this->renew(['groups' => ['plots-prune']]);
        self::assertSame([$this->member->toRfc4122() => 'claim'], TenancyRows::originsOf($this->group));

        $this->renew([]);
        self::assertSame([], TenancyRows::originsOf($this->group));
    }

    public function testTheRolesOfTheGroupComeWithTheClaimAndGoWithIt(): void
    {
        $role = self::call($this->client, 'POST', $this->path('roles'), $this->ownerToken, ['name' => 'Readers', 'permissions' => ['can_view_audit_log']]);
        self::assertIsString($role['id'] ?? null);
        self::call($this->client, 'PUT', $this->path(sprintf('roles/%s/groups/%s', $role['id'], $this->group)), $this->ownerToken);
        self::assertResponseStatusCodeSame(204);
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);

        $this->login(['groups' => 'plots-prune']);
        self::assertSame(['can_view_tenant', 'can_view_audit_log'], $this->permissions());

        $this->login([]);
        self::assertSame(['can_view_tenant'], $this->permissions());
    }

    public function testAMemberAddedByHandSurvivesALoginWithoutTheValue(): void
    {
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);
        $this->addByHand();

        $this->login(['groups' => ['plots-prune']]);
        self::assertSame([$this->member->toRfc4122() => 'manual'], TenancyRows::originsOf($this->group));
        $this->login([]);

        self::assertSame([$this->member->toRfc4122() => 'manual'], TenancyRows::originsOf($this->group));
        self::assertTrue($this->holdsTheGroup());
    }

    public function testAMemberOfTheClaimWhoIsAddedByHandStaysWithAnEntryOfTheirOwnInTheAuditLog(): void
    {
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);
        $this->login(['groups' => ['plots-prune']]);

        $this->addByHand();
        $this->login([]);

        self::assertSame([$this->member->toRfc4122() => 'manual'], TenancyRows::originsOf($this->group));
        self::assertSame([AccessAuditEmitter::PERMISSION_CHANGED], array_column(TenancyRows::eventsOf($this->owner), 'type'));
    }

    public function testAMemberRemovedByHandComesBackWithTheNextLoginThatNamesTheGroup(): void
    {
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);
        $this->login(['groups' => ['plots-prune']]);
        $members = self::call($this->client, 'GET', $this->path(sprintf('groups/%s/members', $this->group)), $this->ownerToken);
        self::assertSame([['userId' => $this->member->toRfc4122(), 'displayName' => null, 'email' => null, 'origin' => 'claim']], $members['items'] ?? null);

        self::call($this->client, 'DELETE', $this->path(sprintf('groups/%s/members/%s', $this->group, $this->member->toRfc4122())), $this->ownerToken);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([], TenancyRows::originsOf($this->group));

        $this->login(['groups' => ['plots-prune']]);
        self::assertSame([$this->member->toRfc4122() => 'claim'], TenancyRows::originsOf($this->group));
    }

    public function testNobodyWithoutAMembershipJoinsAGroupNotEvenAnAdminOfTheOrganization(): void
    {
        $organization = StoredTenants::organization(self::getContainer(), $this->member);
        $administered = StoredTenants::create(self::getContainer(), owner: $this->owner, organizationId: $organization);
        $others = StoredTenants::create(self::getContainer(), owner: $this->owner);
        $groups = [StoredTenants::addGroup(self::getContainer(), $administered, 'Pruners'), StoredTenants::addGroup(self::getContainer(), $others, 'Pruners')];
        self::followGroupClaim(['plots-prune', $administered, $groups[0]], ['plots-prune', $others, $groups[1]]);

        $this->login(['groups' => ['plots-prune']]);

        self::assertSame([[], []], array_map(TenancyRows::originsOf(...), $groups));
        self::assertSame([[], []], [TenancyRows::eventsOfService('identity', $administered), TenancyRows::eventsOfService('identity', $others)]);
    }

    public function testEachChangeIsAnEventAndAnAuditEntryOfTheTenantWithTheServiceAsItsActor(): void
    {
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);
        $this->login(['groups' => ['plots-prune']]);
        $this->login([]);

        $events = [];
        foreach (TenancyRows::eventsOfService('identity', $this->tenant) as $event) {
            $payload = json_decode($event['payload'], flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $payload);
            new EventContract(dirname(__DIR__, 7) . '/contracts/events', $event['type'])->assertProduced($payload);
            self::assertObjectNotHasProperty('onbehalfof', $payload);
            $events[] = [$event['type'], $payload->data ?? null];
        }
        $relation = static fn(string $change, Uuid $user, Ulid $tenant, Ulid $group): stdClass => (object) ['change' => $change, 'subject' => 'user:' . $user->toRfc4122(), 'relation' => 'member', 'object' => sprintf('group:%s/%s', $tenant, $group)];
        self::assertEquals([
            [OutboxTenancyEvents::GROUP_MEMBER_ADDED, (object) ['userId' => $this->member->toRfc4122()]],
            [AccessAuditEmitter::PERMISSION_CHANGED, $relation('grant', $this->member, $this->tenant, $this->group)],
            [OutboxTenancyEvents::GROUP_MEMBER_REMOVED, (object) ['userId' => $this->member->toRfc4122()]],
            [AccessAuditEmitter::PERMISSION_CHANGED, $relation('revoke', $this->member, $this->tenant, $this->group)],
        ], $events);
        self::assertSame([], TenancyRows::eventsOf($this->member, tenantId: $this->tenant));
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[TestWith([['groups' => 'plots-prune'], true])]
    #[TestWith([['groups' => ['plots-prune', 7, ['x']]], true])]
    #[TestWith([['groups' => []], false])]
    #[TestWith([[], false])]
    #[TestWith([['groups' => 7], true])]
    #[TestWith([['_claim_names' => ['groups' => 'src1'], '_claim_sources' => ['src1' => ['endpoint' => 'https://directory.test/groups']]], true])]
    public function testAMissingClaimNamesNoGroupAndOneThatTheTokenDoesNotTellChangesNothing(array $claims, bool $stays): void
    {
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);
        $this->login(['groups' => ['plots-prune']]);
        CapturedLog::clear();

        $this->login($claims);

        self::assertSame($stays ? [$this->member->toRfc4122() => 'claim'] : [], TenancyRows::originsOf($this->group));
        $told = [] === array_filter(CapturedLog::messages(), static fn(string $message): bool => str_contains($message, 'does not tell the values of the group claim groups'));
        self::assertSame(!is_int($claims['groups'] ?? null) && !array_key_exists('_claim_names', $claims), $told);
        self::assertStringNotContainsString('plots-prune', CapturedLog::output());
    }

    public function testTheClaimOfTheUserinfoEndpointCountsToo(): void
    {
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);
        $saved = [$_SERVER['OIDC_ACCESS_TOKEN_HANDLER'] ?? null, $_ENV['OIDC_ACCESS_TOKEN_HANDLER'] ?? null];
        $_SERVER['OIDC_ACCESS_TOKEN_HANDLER'] = $_ENV['OIDC_ACCESS_TOKEN_HANDLER'] = 'oidc_user_info';

        try {
            $this->login(['groups' => ['plots-prune']]);
        } finally {
            [$_SERVER['OIDC_ACCESS_TOKEN_HANDLER'], $_ENV['OIDC_ACCESS_TOKEN_HANDLER']] = $saved;
        }

        self::assertSame([$this->member->toRfc4122() => 'claim'], TenancyRows::originsOf($this->group));
    }

    public function testAMappingThatIsGoneTakesTheMembershipWithItInEveryTenantAndTheFeatureOffLeavesIt(): void
    {
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);
        $this->login(['groups' => ['plots-prune']]);

        self::groupClaim('false', '[]');
        $this->login(['groups' => ['plots-prune']]);
        self::assertSame([$this->member->toRfc4122() => 'claim'], TenancyRows::originsOf($this->group));

        self::followGroupClaim();
        $this->login(['groups' => ['plots-prune']]);
        self::assertSame([], TenancyRows::originsOf($this->group));
        self::assertFalse($this->holdsTheGroup());
    }

    public function testAGroupThatIsFullGoneOrOfAnotherTenantAndATenantThatIsNotActiveLeaveTheLoginAndTheOtherGroups(): void
    {
        $full = StoredTenants::addGroup(self::getContainer(), $this->tenant, 'Growers');
        TenancyRows::fill($full);
        $suspended = StoredTenants::create(self::getContainer(), TenantStatus::Suspended, $this->owner);
        StoredTenants::addMember(self::getContainer(), $suspended, $this->member);
        $foreign = StoredTenants::addGroup(self::getContainer(), $suspended, 'Pruners');
        self::followGroupClaim(
            ['plots-prune', $this->tenant, $full],
            ['plots-prune', $this->tenant, new Ulid()],
            ['plots-prune', $this->tenant, $foreign],
            ['plots-prune', $suspended, $foreign],
            ['plots-prune', $this->tenant, $this->group],
        );

        $this->login(['groups' => ['plots-prune']]);

        self::assertSame([[], [], [$this->member->toRfc4122() => 'claim']], array_map(TenancyRows::originsOf(...), [$full, $foreign, $this->group]));
        $messages = implode("\n", CapturedLog::messages());
        self::assertStringContainsString(sprintf('the group %s of the tenant %s, which takes in no more members', $full, $this->tenant), $messages);
        self::assertStringContainsString(sprintf('the group %s of the tenant %s, which does not exist', $foreign, $this->tenant), $messages);
        self::assertStringContainsString(sprintf('in the tenant %s do not follow the group claim, because the tenant is not active', $suspended), $messages);
    }

    public function testAnInvalidMappingFailsTheReadinessAndLeavesTheLoginAndTheGroups(): void
    {
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);
        $this->login(['groups' => ['plots-prune']]);
        self::groupClaim('true', '[{"value": "plots-prune"}]');

        $this->login([]);

        self::assertSame([$this->member->toRfc4122() => 'claim'], TenancyRows::originsOf($this->group));
        self::assertContains('The mapping of the group claim is invalid, so the groups of the user stay as they are.', CapturedLog::messages());
        $this->client->request('GET', '/health/ready');
        self::assertResponseStatusCodeSame(503);
    }

    public function testARevocationThatOpenFgaDoesNotTakeLeavesTheGroupToTheNextLogin(): void
    {
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);
        $this->login(['groups' => ['plots-prune']]);

        $this->failWritesTo($this->group, new TransportException('OpenFGA is away.'));
        $this->login([]);

        self::assertSame([$this->member->toRfc4122() => 'claim'], TenancyRows::originsOf($this->group));
        self::assertTrue($this->holdsTheGroup());
        self::assertCount(2, TenancyRows::eventsOfService('identity', $this->tenant));
        self::assertStringContainsString(sprintf('in the tenant %s could not follow the group claim', $this->tenant), implode("\n", CapturedLog::messages()));

        $this->failWritesTo(null);
        $this->login([]);
        self::assertSame([], TenancyRows::originsOf($this->group));
        self::assertFalse($this->holdsTheGroup());
    }

    public function testAGrantThatOpenFgaDoesNotTakeIsWrittenAtTheNextLogin(): void
    {
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);
        $this->failWritesTo($this->group, new TransportException('OpenFGA is away.'));
        $this->login(['groups' => ['plots-prune']]);
        self::assertSame([$this->member->toRfc4122() => 'claim'], TenancyRows::originsOf($this->group));
        self::assertFalse($this->holdsTheGroup());

        $this->failWritesTo(null);
        $this->login(['groups' => ['plots-prune']]);

        self::assertTrue($this->holdsTheGroup());
        self::assertSame([[1, 2]], array_map(static fn(array $row): array => [$row['member_count'], $row['version']], TenancyRows::groupsOf($this->tenant)));
        self::assertCount(2, TenancyRows::eventsOfService('identity', $this->tenant));
    }

    public function testARevocationThatOpenFgaDoesNotTakeEndsTheRun(): void
    {
        [$other, $otherGroup] = $this->otherTenant();
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group], ['plots-prune', $other, $otherGroup]);
        $this->login(['groups' => ['plots-prune']]);

        $writes = 0;
        $this->client->disableReboot();
        $http = self::getContainer()->get(RecordingHttpClient::class);
        self::assertInstanceOf(RecordingHttpClient::class, $http);
        $http->before = static function (string $url) use (&$writes): void {
            if (str_ends_with($url, '/write')) {
                ++$writes;
                throw new TransportException('OpenFGA is away.');
            }
        };
        $this->login([]);

        self::assertSame(1, $writes);
        self::assertCount(2, [...array_values(TenancyRows::originsOf($this->group)), ...array_values(TenancyRows::originsOf($otherGroup))]);
    }

    public function testALoginDoesNotWaitLongForAGroupThatAnotherCommandHolds(): void
    {
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);

        $this->loginWhileLocked(members: false);
        self::assertSame([], TenancyRows::originsOf($this->group));
        self::assertStringContainsString('could not follow the group claim', implode("\n", CapturedLog::messages()));

        $this->login(['groups' => ['plots-prune']]);
        self::assertSame([$this->member->toRfc4122() => 'claim'], TenancyRows::originsOf($this->group));
    }

    public function testALoginThatChangesNothingDoesNotWaitLongForItsMembersThatAnotherCommandHolds(): void
    {
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);
        $this->login(['groups' => ['plots-prune']]);

        $this->loginWhileLocked(members: true);

        self::assertContains('A callback after the commit of the tenant transaction failed.', CapturedLog::messages());
        self::assertSame([$this->member->toRfc4122() => 'claim'], TenancyRows::originsOf($this->group));
        self::assertTrue($this->holdsTheGroup());
    }

    public function testALoginThatKeepsAGroupAndJoinsAnotherWritesTheirTuplesAtOnce(): void
    {
        $other = StoredTenants::addGroup(self::getContainer(), $this->tenant, 'Waterers');
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group], ['plots-water', $this->tenant, $other]);
        $this->login(['groups' => ['plots-prune']]);
        $this->client->disableReboot();
        $http = self::getContainer()->get(RecordingHttpClient::class);
        self::assertInstanceOf(RecordingHttpClient::class, $http);
        $before = count($http->requests);

        $this->login(['groups' => ['plots-prune', 'plots-water']]);

        self::assertCount(1, array_filter(array_slice($http->requests, $before), static fn(array $request): bool => str_ends_with($request['url'], '/write')));
        self::assertTrue(TupleReads::holds(self::getContainer(), 'user:' . $this->member->toRfc4122(), 'member', sprintf('group:%s/%s', $this->tenant, $other)));
        self::assertTrue($this->holdsTheGroup());
    }

    public function testAFailureInOneTenantLeavesTheOthersToFollow(): void
    {
        [$other, $otherGroup] = $this->otherTenant();
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group], ['plots-prune', $other, $otherGroup]);
        $this->login(['groups' => ['plots-prune']]);

        $this->failWritesTo($this->group, new RuntimeException('Not a failure of OpenFGA.'));
        $this->login([]);

        self::assertSame([[$this->member->toRfc4122() => 'claim'], []], [TenancyRows::originsOf($this->group), TenancyRows::originsOf($otherGroup)]);
    }

    public function testTheTenantsLeftWhenTheTimeIsUpWaitForTheNextLogin(): void
    {
        [$other, $otherGroup] = $this->otherTenant();
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group], ['plots-prune', $other, $otherGroup]);
        $this->login(['groups' => ['plots-prune']]);

        $this->client->disableReboot();
        $http = self::getContainer()->get(RecordingHttpClient::class);
        self::assertInstanceOf(RecordingHttpClient::class, $http);
        $http->before = static function (string $url): void {
            if (str_ends_with($url, '/write')) {
                Clock::set(new MockClock('+61 seconds'));
            }
        };
        $this->login([]);

        self::assertCount(1, [...TenancyRows::originsOf($this->group), ...TenancyRows::originsOf($otherGroup)]);
        self::assertStringContainsString('1 tenants wait for the next login', implode("\n", CapturedLog::messages()));

        $http->before = null;
        Clock::set(new NativeClock());
        $this->login([]);
        self::assertSame([[], []], [TenancyRows::originsOf($this->group), TenancyRows::originsOf($otherGroup)]);
    }

    public function testAGuestWhoAcceptsAnInvitationIsInTheirGroupsAtOnce(): void
    {
        self::followGroupClaim(['plots-prune', $this->tenant, $this->group]);
        $subject = Uuid::v4()->toRfc4122();
        $token = StubOidcProvider::accessToken($subject, ['groups' => ['plots-prune']]);
        $guest = AuthorizationTuples::principalOf($token);
        self::startSession($this->client, $token);
        self::assertSame([], TenancyRows::originsOf($this->group));
        $invitation = InvitationToken::generate();
        StoredTenants::addInvitation(self::getContainer(), $this->tenant, $this->owner, 'jo@example.com', $invitation);

        $accepted = self::call($this->client, 'POST', '/v1/me/accept-invitation', $token, ['token' => $invitation->reveal()]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['tenantId' => (string) $this->tenant], $accepted);
        self::assertSame([$guest->toRfc4122() => 'claim'], TenancyRows::originsOf($this->group));
        self::assertTrue(TupleReads::holds(self::getContainer(), 'user:' . $guest->toRfc4122(), 'member', sprintf('group:%s/%s', $this->tenant, $this->group)));
        self::assertSame([OutboxTenancyEvents::GROUP_MEMBER_ADDED, AccessAuditEmitter::PERMISSION_CHANGED], array_column(TenancyRows::eventsOfService('identity', $this->tenant), 'type'));
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function login(array $claims): void
    {
        self::startSession($this->client, StubOidcProvider::accessToken($this->subject, $claims));
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function renew(array $claims): void
    {
        self::call($this->client, 'PUT', '/v1/me/session', StubOidcProvider::accessToken($this->subject, $claims));
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * Logs in with the value while another session holds the group or its members, and waits 100 ms for each lock.
     */
    private function loginWhileLocked(bool $members): void
    {
        $saved = [$_SERVER['GROUP_CLAIM_LOCK_TIMEOUT'] ?? null, $_ENV['GROUP_CLAIM_LOCK_TIMEOUT'] ?? null];
        $_SERVER['GROUP_CLAIM_LOCK_TIMEOUT'] = $_ENV['GROUP_CLAIM_LOCK_TIMEOUT'] = '100';
        try {
            $start = microtime(true);
            TenancyRows::whileLocked($this->group, fn() => $this->login(['groups' => ['plots-prune']]), $members);
            self::assertLessThan(15.0, microtime(true) - $start);
        } finally {
            [$_SERVER['GROUP_CLAIM_LOCK_TIMEOUT'], $_ENV['GROUP_CLAIM_LOCK_TIMEOUT']] = $saved;
        }
    }

    private function addByHand(): void
    {
        self::call($this->client, 'PUT', $this->path(sprintf('groups/%s/members/%s', $this->group, $this->member->toRfc4122())), $this->ownerToken);
        self::assertResponseStatusCodeSame(204);
    }

    private function holdsTheGroup(): bool
    {
        return TupleReads::holds(self::getContainer(), 'user:' . $this->member->toRfc4122(), 'member', sprintf('group:%s/%s', $this->tenant, $this->group));
    }

    private function permissions(): mixed
    {
        return self::call($this->client, 'GET', $this->path('me/permissions'), StubOidcProvider::accessToken($this->subject))['permissions'] ?? null;
    }

    /**
     * @return array{Ulid, Ulid} another tenant of the member and a group of it
     */
    private function otherTenant(): array
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: $this->owner);
        StoredTenants::addMember(self::getContainer(), $tenant, $this->member);

        return [$tenant, StoredTenants::addGroup(self::getContainer(), $tenant, 'Pruners')];
    }

    /**
     * Lets the later requests of the client fail where they write a tuple of the group, or none with null.
     */
    private function failWritesTo(?Ulid $group, ?RuntimeException $failure = null): void
    {
        $this->client->disableReboot();
        $http = self::getContainer()->get(RecordingHttpClient::class);
        self::assertInstanceOf(RecordingHttpClient::class, $http);
        $http->before = null === $group || null === $failure ? null : static function (string $url, mixed $json) use ($group, $failure): void {
            if (str_ends_with($url, '/write') && str_contains(json_encode($json, JSON_THROW_ON_ERROR), (string) $group)) {
                throw $failure;
            }
        };
    }

    private function path(string $below): string
    {
        return sprintf('/v1/tenants/%s/%s', $this->tenant, $below);
    }
}
