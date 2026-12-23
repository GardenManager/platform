<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\Command\AcceptInvitationCommandHandler;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\ConcurrentCallers;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Requests that use one invitation or one user at the same time, each in a process of its own. Each found the
 * invitation open before a lock, which this test releases, held it at the lock that its command takes.
 */
#[CoversClass(AcceptInvitationCommandHandler::class)]
final class ConcurrentAcceptInvitationTest extends WebTestCase
{
    use ApiRequests;
    use ConcurrentCallers;
    use RecordsSpans;

    private const string ACCEPT = '/v1/me/accept-invitation';

    private KernelBrowser $client;
    private Uuid $owner;
    private Ulid $tenant;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        [, $this->owner] = $this->user();
        $this->tenant = StoredTenants::create(self::getContainer(), owner: $this->owner);
    }

    public function testOfTwoUsersWhoAcceptOneTokenAtTheSameTimeOneBecomesAMember(): void
    {
        [$first] = $this->user();
        [$second] = $this->user();
        $token = $this->invitation('jo@example.com')[0];

        $answers = self::raceAtTheTenant([$first, $second], self::presenting($token));

        self::assertSame([200, 410], self::statuses($answers));
        self::assertContains('invitation-already-accepted', self::types($answers));
        self::assertSame(['owner', 'member'], array_column(TenancyRows::membershipsOf($this->tenant->toRfc4122()), 'role'));
        self::assertSame([['accepted', 2]], array_map(static fn(array $row): array => [$row['status'], $row['version']], TenancyRows::invitationsOf($this->tenant)));
    }

    public function testAUserWhoAcceptsTwoInvitationsAtTheSameTimeUsesOneUp(): void
    {
        [$guest] = $this->user();
        $bodies = array_map(fn(string $email): string => self::presenting($this->invitation($email)[0]), ['jo@example.com', 'sam@example.com']);

        $answers = self::raceAtTheTenant([$guest, $guest], $bodies);

        self::assertSame([200, 409], self::statuses($answers));
        self::assertContains('already-member', self::types($answers));
        self::assertCount(2, TenancyRows::membershipsOf($this->tenant->toRfc4122()));
        $statuses = array_column(TenancyRows::invitationsOf($this->tenant), 'status');
        sort($statuses);
        self::assertSame(['accepted', 'pending'], $statuses);
    }

    public function testAnInvitationThatIsRevokedWhileItIsAcceptedAdmitsNobody(): void
    {
        [$guest] = $this->user();
        [$token, $id] = $this->invitation('jo@example.com');
        [$connection, $transaction] = self::database();
        $context = self::getContainer()->get(TenantContext::class);
        self::assertInstanceOf(TenantContext::class, $context);
        $context->reset();
        $context->enter($this->tenant);

        $transaction->begin();
        try {
            $connection->update('invitation', ['status' => 'revoked', 'email' => null], ['id' => Ulid::fromString($id)->toRfc4122()]);
            $caller = self::start(['POST', self::ACCEPT, $guest, '0', '{}'], self::presenting($token));
            $blocked = self::blocked($connection, 1);
        } finally {
            $transaction->commit();
        }
        $answer = self::finish($caller);

        self::assertSame([1, 410, 'invitation-revoked'], [$blocked, $answer['status'], $answer['body']['type'] ?? null], $answer['output']);
        self::assertSame(['revoked'], array_column(TenancyRows::invitationsOf($this->tenant), 'status'));
        self::assertCount(1, TenancyRows::membershipsOf($this->tenant->toRfc4122()));
    }

    /**
     * Whichever of the two gets the lock of the invitation first: the acceptance still finds a member, or finds the
     * invitation revoked.
     */
    public function testAMemberWhoAcceptsAnotherInvitationWhileTheyAreRemovedStaysRemoved(): void
    {
        [$owner, $ownerId] = $this->user();
        StoredTenants::addOwner(self::getContainer(), $this->tenant, $ownerId);
        [$guest, $guestId] = $this->user();
        StoredTenants::addMember(self::getContainer(), $this->tenant, $guestId);
        self::startSession($this->client, StubOidcProvider::accessToken($guest, ['email' => 'jo@example.com']));
        $token = $this->invitation('jo@example.com')[0];

        $answers = self::race(
            ...self::database(),
            block: static fn(Connection $connection): int|string => $connection->executeStatement('LOCK TABLE invitation IN EXCLUSIVE MODE'),
            path: [sprintf('/v1/tenants/%s/members/%s', $this->tenant, $guestId->toRfc4122()), self::ACCEPT],
            subject: [$owner, $guest],
            arguments: ['{"email":"jo@example.com"}'],
            body: [null, self::presenting($token)],
            method: ['DELETE', 'POST'],
        );

        self::assertSame(204, $answers[0]['status'] ?? null, self::outputs($answers));
        self::assertContains($answers[1]['body']['type'] ?? null, ['already-member', 'invitation-revoked'], self::outputs($answers));
        self::assertSame(['owner', 'owner'], array_column(TenancyRows::membershipsOf($this->tenant->toRfc4122()), 'role'));
        self::assertSame(['revoked'], array_column(TenancyRows::invitationsOf($this->tenant), 'status'));
        self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . $guestId->toRfc4122(), 'member', 'tenant:' . $this->tenant));
    }

    public function testAnInvitationThatSomeoneElseAcceptsWhileTheUserOfItsAddressIsRemovedStaysAccepted(): void
    {
        [$owner, $ownerId] = $this->user();
        StoredTenants::addOwner(self::getContainer(), $this->tenant, $ownerId);
        [$guest, $guestId] = $this->user();
        StoredTenants::addMember(self::getContainer(), $this->tenant, $guestId);
        self::startSession($this->client, StubOidcProvider::accessToken($guest, ['email' => 'jo@example.com']));
        $id = $this->invitation('jo@example.com')[1];
        [$connection, $transaction] = self::database();
        $context = self::getContainer()->get(TenantContext::class);
        self::assertInstanceOf(TenantContext::class, $context);
        $context->reset();
        $context->enter($this->tenant);

        $transaction->begin();
        try {
            $connection->update('invitation', ['status' => 'accepted', 'email' => null], ['id' => Ulid::fromString($id)->toRfc4122()]);
            $caller = self::start(['DELETE', sprintf('/v1/tenants/%s/members/%s', $this->tenant, $guestId->toRfc4122()), $owner, '0', '{}'], null);
            $blocked = self::blocked($connection, 1);
        } finally {
            $transaction->commit();
        }
        $answer = self::finish($caller);

        self::assertSame([1, 204], [$blocked, $answer['status']], $answer['output']);
        self::assertSame(['accepted'], array_column(TenancyRows::invitationsOf($this->tenant), 'status'));
        self::assertSame(['owner', 'owner'], array_column(TenancyRows::membershipsOf($this->tenant->toRfc4122()), 'role'));
    }

    /**
     * Holds every request at the lock of the tenant that its command takes.
     *
     * @param non-empty-list<string>        $subjects
     * @param string|non-empty-list<string> $body
     *
     * @return list<array{status: int, replayed: string|null, body: array<array-key, mixed>, output: string}>
     */
    private static function raceAtTheTenant(array $subjects, string|array $body): array
    {
        return self::race(
            ...self::database(),
            block: static fn(Connection $connection): int|string => $connection->executeStatement('LOCK TABLE tenant IN EXCLUSIVE MODE'),
            path: self::ACCEPT,
            subject: $subjects,
            arguments: ['{}'],
            body: $body,
        );
    }

    /**
     * @return array{Connection, TenantTransaction}
     */
    private static function database(): array
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(TenantTransaction::class, $transaction);

        return [$connection, $transaction];
    }

    /**
     * @return array{string, Uuid} the subject and the principal id of a user with a user record
     */
    private function user(): array
    {
        $subject = Uuid::v4()->toRfc4122();
        $token = StubOidcProvider::accessToken($subject);
        self::startSession($this->client, $token);

        return [$subject, AuthorizationTuples::principalOf($token)];
    }

    /**
     * @return array{string, string} the token and the id of a new invitation
     */
    private function invitation(string $email): array
    {
        $token = InvitationToken::generate();

        return [$token->reveal(), (string) StoredTenants::addInvitation(self::getContainer(), $this->tenant, $this->owner, $email, $token)];
    }

    private static function presenting(string $token): string
    {
        return json_encode(['token' => $token], JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<array{status: int, output: string, ...}> $answers
     *
     * @return list<int>
     */
    private static function statuses(array $answers): array
    {
        $statuses = array_column($answers, 'status');
        sort($statuses);
        self::assertNotContains(500, $statuses, self::outputs($answers));

        return $statuses;
    }

    /**
     * @param list<array{body: array<array-key, mixed>, ...}> $answers
     *
     * @return list<mixed>
     */
    private static function types(array $answers): array
    {
        return array_map(static fn(array $answer): mixed => $answer['body']['type'] ?? null, $answers);
    }

    /**
     * @param list<array{output: string, ...}> $answers
     */
    private static function outputs(array $answers): string
    {
        return implode("\n", array_column($answers, 'output'));
    }
}
