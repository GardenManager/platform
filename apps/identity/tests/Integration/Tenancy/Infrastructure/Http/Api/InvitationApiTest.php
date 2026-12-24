<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Command\CreateInvitationCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\ResendInvitationCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\RevokeInvitationCommandHandler;
use GardenManager\Identity\Tenancy\Application\InvitationDelivery;
use GardenManager\Identity\Tenancy\Application\Query\GetInvitationQueryHandler;
use GardenManager\Identity\Tenancy\Application\Query\ListInvitationsQueryHandler;
use GardenManager\Identity\Tenancy\Application\View\InvitationView;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\CreateInvitationProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\IdCursor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\InvitationProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\InvitationsProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\ResendInvitationProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\RevokeInvitationProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\RolesResource;
use GardenManager\Identity\Tenancy\Infrastructure\Http\ValkeyInvitationLimits;
use GardenManager\Identity\Tenancy\Infrastructure\Http\ValkeyLimitStorage;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxInvitationEmails;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\InvitationEmailCommands;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedLogs;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The invitations of a tenant through the API, against the OpenFGA, the Valkey and the database of the test run, with
 * access tokens of the stub provider.
 */
#[CoversClass(CreateInvitationProcessor::class)]
#[CoversClass(ResendInvitationProcessor::class)]
#[CoversClass(RevokeInvitationProcessor::class)]
#[CoversClass(InvitationProvider::class)]
#[CoversClass(InvitationsProvider::class)]
#[CoversClass(CreateInvitationCommandHandler::class)]
#[CoversClass(ResendInvitationCommandHandler::class)]
#[CoversClass(RevokeInvitationCommandHandler::class)]
#[CoversClass(GetInvitationQueryHandler::class)]
#[CoversClass(ListInvitationsQueryHandler::class)]
#[CoversClass(InvitationView::class)]
#[CoversClass(InvitationDelivery::class)]
#[CoversClass(OutboxInvitationEmails::class)]
#[CoversClass(ValkeyInvitationLimits::class)]
#[CoversClass(ValkeyLimitStorage::class)]
final class InvitationApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private const array SETTINGS = ['INVITATION_EMAILS_PER_USER_AND_HOUR', 'INVITATION_EMAILS_PER_TENANT_AND_DAY', 'REDIS_URL'];

    private KernelBrowser $client;
    private string $token;
    private Uuid $owner;
    private Ulid $tenant;
    /** @var array<string, mixed> */
    private array $settings = [];

    protected function setUp(): void
    {
        foreach (self::SETTINGS as $name) {
            $this->settings[$name] = $_SERVER[$name] ?? null;
        }
        CapturedLog::clear();
        $this->client = self::createClient();
        $this->token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Alex Gardener']);
        $this->owner = AuthorizationTuples::principalOf($this->token);
        $this->tenant = StoredTenants::create(self::getContainer(), owner: $this->owner, name: 'North plots');
        self::startSession($this->client, $this->token);
    }

    protected function tearDown(): void
    {
        foreach ($this->settings as $name => $value) {
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
        parent::tearDown();
    }

    public function testSomeoneWithoutAUserRecordInvitesNobody(): void
    {
        $invitation = StoredTenants::addInvitation(self::getContainer(), $this->tenant, $this->owner, 'sam@example.com', InvitationToken::generate());
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        AuthorizationTuples::owner(self::getContainer(), $this->tenant, AuthorizationTuples::principalOf($token));

        foreach (['' => ['email' => 'kim@example.com'], '/' . $invitation . '/resend' => null] as $path => $json) {
            $problem = self::call($this->client, 'POST', sprintf('/v1/tenants/%s/invitations%s', $this->tenant, $path), $token, $json);

            self::assertResponseStatusCodeSame(404);
            self::assertSame('user-not-found', $problem['type'] ?? null);
        }
    }

    public function testInvitesSomeoneAndAsksForTheEmailWithTheLink(): void
    {
        $invitation = $this->invite(' Jo@Example.com ');

        self::assertResponseStatusCodeSame(201);
        self::assertIsString($invitation['id'] ?? null);
        self::assertResponseHeaderSame('Location', $this->invitations($invitation['id']));
        self::assertSame(['id', 'tenantId', 'email', 'status', 'inviterId', 'createdAt', 'expiresAt'], array_keys($invitation));
        self::assertSame([(string) $this->tenant, 'jo@example.com', 'pending', $this->owner->toRfc4122()], [$invitation['tenantId'] ?? null, $invitation['email'] ?? null, $invitation['status'] ?? null, $invitation['inviterId'] ?? null]);
        self::assertIsString($invitation['createdAt'] ?? null);
        self::assertIsString($invitation['expiresAt'] ?? null);
        self::assertEquals(new DateTimeImmutable($invitation['createdAt'])->modify('+7 days'), new DateTimeImmutable($invitation['expiresAt']));
        self::assertSame($invitation, self::call($this->client, 'GET', $this->invitations($invitation['id']), $this->token));

        $emails = InvitationEmailCommands::of($this->owner);
        self::assertCount(1, $emails);
        unset($emails[0]['data']['sealedLink']);
        self::assertEquals(['recipient' => 'jo@example.com', 'tenantName' => 'North plots', 'inviterName' => 'Alex Gardener'], array_diff_key($emails[0]['data'], ['expiresAt' => null]));
        self::assertIsString($emails[0]['data']['expiresAt'] ?? null);
        self::assertSame(strtotime($invitation['expiresAt']), strtotime($emails[0]['data']['expiresAt']));
        self::assertSame([[Ulid::fromString($invitation['id'])->toRfc4122(), 'jo@example.com', hash('sha256', $emails[0]['token']), 'pending', 1]], array_map(array_values(...), TenancyRows::invitationsOf($this->tenant)));
        self::assertSame([['identity.invitation.created.v1', 1, ['inviterId' => $this->owner->toRfc4122(), 'expiresAt' => '…']]], $this->facts());
    }

    public function testSendingAgainReplacesTheLinkAndRestartsTheLifetimeAlsoOnceItExpired(): void
    {
        $id = $this->inviteId('jo@example.com');
        TenancyRows::expireInvitation($id);
        self::assertSame('expired', self::call($this->client, 'GET', $this->invitations($id), $this->token)['status'] ?? null);

        $resent = self::call($this->client, 'POST', $this->invitations($id, '/resend'), $this->token);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([$id, 'pending', 'jo@example.com'], [$resent['id'] ?? null, $resent['status'] ?? null, $resent['email'] ?? null]);
        self::assertIsString($resent['expiresAt'] ?? null);
        self::assertGreaterThan(time() + 6 * 86400, strtotime($resent['expiresAt']));
        $emails = InvitationEmailCommands::of($this->owner);
        self::assertCount(2, $emails);
        self::assertNotSame($emails[0]['token'], $emails[1]['token']);
        self::assertSame([hash('sha256', $emails[1]['token'])], array_column(TenancyRows::invitationsOf($this->tenant), 'token_hash'));
        self::assertSame([['identity.invitation.created.v1', 1], ['identity.invitation.resent.v1', 2]], array_map(static fn(array $fact): array => array_slice($fact, 0, 2), $this->facts()));
    }

    public function testRevokingClosesTheInvitationErasesItsAddressAndMakesRoomForAnother(): void
    {
        $id = $this->inviteId('jo@example.com');

        $revoked = self::call($this->client, 'POST', $this->invitations($id, '/revoke'), $this->token);

        self::assertResponseStatusCodeSame(200);
        self::assertArrayHasKey('email', $revoked);
        self::assertSame([$id, null, 'revoked'], [$revoked['id'] ?? null, $revoked['email'], $revoked['status'] ?? null]);
        self::assertSame([[null, 'revoked', 2]], array_map(static fn(array $row): array => [$row['email'], $row['status'], $row['version']], TenancyRows::invitationsOf($this->tenant)));
        self::assertSame(['identity.invitation.revoked.v1', 2, ['inviterId' => $this->owner->toRfc4122()]], $this->facts()[1] ?? null);
        self::assertCount(1, InvitationEmailCommands::of($this->owner));

        $this->invite('jo@example.com');
        self::assertResponseStatusCodeSame(201);
    }

    public function testARepeatedInvitationOrResendSendsNoSecondEmailAndKeepsTheLink(): void
    {
        $key = ['Idempotency-Key' => Uuid::v4()->toRfc4122()];
        $invitation = $this->invite('jo@example.com', $key);
        self::assertIsString($invitation['id'] ?? null);
        self::assertSame($invitation, $this->invite('jo@example.com', $key));
        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Idempotency-Replayed', 'true');
        self::assertCount(1, InvitationEmailCommands::of($this->owner));

        $key = ['Idempotency-Key' => Uuid::v4()->toRfc4122()];
        $resent = self::call($this->client, 'POST', $this->invitations($invitation['id'], '/resend'), $this->token, null, $key);
        self::assertSame($resent, self::call($this->client, 'POST', $this->invitations($invitation['id'], '/resend'), $this->token, null, $key));

        $emails = InvitationEmailCommands::of($this->owner);
        self::assertCount(2, $emails);
        self::assertSame([hash('sha256', $emails[1]['token'])], array_column(TenancyRows::invitationsOf($this->tenant), 'token_hash'));
    }

    public function testClosingAnInvitationErasesItsAddressFromTheRecordedAnswersAndKeepsTheirKeysUsed(): void
    {
        $guest = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Kim Example']);
        self::startSession($this->client, $guest);
        foreach (['revoke', 'accept'] as $close) {
            $address = $close . '.secret@example.com';
            $key = ['Idempotency-Key' => Uuid::v4()->toRfc4122()];
            $invitation = $this->invite($address, $key);
            self::assertIsString($invitation['id'] ?? null);
            self::call($this->client, 'POST', $this->invitations($invitation['id'], '/resend'), $this->token);
            self::assertStringContainsString($address, TenancyRows::everything()['idempotency_key'] ?? '');

            if ('revoke' === $close) {
                self::call($this->client, 'POST', $this->invitations($invitation['id'], '/revoke'), $this->token);
            } else {
                $emails = InvitationEmailCommands::of($this->owner);
                self::call($this->client, 'POST', '/v1/me/accept-invitation', $guest, ['token' => array_last($emails)['token'] ?? '']);
            }
            self::assertResponseStatusCodeSame(200);

            self::assertStringNotContainsString($address, TenancyRows::everything()['idempotency_key'] ?? '', $close);
            $repeated = $this->invite($address, $key);
            self::assertSame([$invitation['id'], $invitation['createdAt'] ?? null], [$repeated['id'] ?? null, $repeated['createdAt'] ?? null]);
            self::assertArrayHasKey('email', $repeated);
            self::assertNull($repeated['email']);
            self::assertResponseStatusCodeSame(201);
        }
        self::assertCount(2, TenancyRows::invitationsOf($this->tenant));
        self::assertCount(4, InvitationEmailCommands::of($this->owner));
    }

    #[TestWith(['resend'])]
    #[TestWith(['revoke'])]
    public function testAClosedInvitationIsAConflictAndNothingIsSent(string $action): void
    {
        $id = $this->inviteId('jo@example.com');
        self::call($this->client, 'POST', $this->invitations($id, '/revoke'), $this->token);
        $facts = $this->facts();

        $problem = self::call($this->client, 'POST', $this->invitations($id, '/' . $action), $this->token);

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(['type' => 'invitation-closed', 'title' => 'Invitation closed', 'status' => 409, 'detail' => sprintf('Invitation %s was revoked already.', $id)], $problem);
        self::assertSame($facts, $this->facts());
        self::assertCount(1, InvitationEmailCommands::of($this->owner));
    }

    public function testASecondInvitationForAnAddressIsAConflictThatNamesTheOpenOneAlsoOnceItExpired(): void
    {
        $id = $this->inviteId('jo@example.com');
        TenancyRows::expireInvitation($id);

        $problem = $this->invite('JO@example.com');

        self::assertResponseStatusCodeSame(409);
        self::assertSame(['type' => 'invitation-already-open', 'title' => 'Invitation already open', 'status' => 409, 'detail' => sprintf('The tenant has the open invitation %s for this address; send that one again or revoke it.', $id), 'invitationId' => $id], $problem);
        self::assertCount(1, InvitationEmailCommands::of($this->owner));
        self::assertStringNotContainsStringIgnoringCase('jo@example.com', implode("\n", array_map(static fn(array $record): string => 'debug' === ($record['level'] ?? null) ? '' : json_encode($record, JSON_THROW_ON_ERROR), CapturedLog::records())));
    }

    /**
     * @param array<string, string> $body
     */
    #[TestWith([[]], 'no address')]
    #[TestWith([['email' => ' ']], 'a blank address')]
    #[TestWith([['email' => 'jo']], 'no address at all')]
    #[TestWith([['email' => 'jo@localhost']], 'a host without a domain')]
    #[TestWith([['email' => 'jo@[192.0.2.1]']], 'an address literal')]
    #[TestWith([['email' => 'jo..smith@example.com']], 'an address that HTML takes and the contract refuses')]
    #[TestWith([['email' => "jo@example.com\nBcc: sam@example.com"]], 'a header of the mail')]
    #[TestWith([['email' => 'jö@example.com']], 'an address outside ASCII')]
    #[TestWith([['email' => 'jo@aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.com']], 'an address of more than 254 characters')]
    public function testAnAddressThatTheEmailCannotGoToIsAValidationProblem(array $body): void
    {
        $problem = self::call($this->client, 'POST', $this->invitations(), $this->token, $body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation-failed', $problem['type'] ?? null);
        self::assertIsArray($problem['violations'] ?? null);
        self::assertSame(['email'], array_column($problem['violations'], 'propertyPath'));
        self::assertSame([], TenancyRows::invitationsOf($this->tenant));
        self::assertSame([], InvitationEmailCommands::of($this->owner));
    }

    public function testAMemberWithoutThePermissionAndAStrangerAreForbiddenEveryOperation(): void
    {
        $id = $this->inviteId('jo@example.com');
        $member = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        StoredTenants::addMember(self::getContainer(), $this->tenant, AuthorizationTuples::principalOf($member));
        $stranger = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        $before = TenancyRows::invitationsOf($this->tenant);

        foreach ([[$member, 'permission-denied'], [$stranger, 'tenant-access-revoked']] as [$token, $type]) {
            foreach ([
                ['GET', $this->invitations(), null],
                ['GET', $this->invitations($id), null],
                ['POST', $this->invitations(), ['email' => 'sam@example.com']],
                ['POST', $this->invitations($id, '/resend'), null],
                ['POST', $this->invitations($id, '/revoke'), null],
            ] as [$method, $path, $body]) {
                $problem = self::call($this->client, $method, $path, $token, $body);

                self::assertResponseStatusCodeSame(403, $method . ' ' . $path);
                self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
                self::assertSame($type, $problem['type'] ?? null, $method . ' ' . $path);
            }
        }
        self::assertSame($before, TenancyRows::invitationsOf($this->tenant));
    }

    public function testTheChecksOfTheCommandsReadTheDatastore(): void
    {
        $this->invite('jo@example.com');

        self::assertContains(['check' => sprintf('tenant:%s#can_manage_members@user:%s', $this->tenant, $this->owner->toRfc4122()), 'consistency' => 'HIGHER_CONSISTENCY'], self::openFgaChecks());
    }

    public function testAnInvitationOfAnotherTenantIsNotFound(): void
    {
        $id = $this->inviteId('jo@example.com');
        $other = StoredTenants::create(self::getContainer(), owner: $this->owner);

        foreach ([['GET', ''], ['POST', '/resend'], ['POST', '/revoke']] as [$method, $action]) {
            $problem = self::call($this->client, $method, sprintf('/v1/tenants/%s/invitations/%s%s', $other, $id, $action), $this->token);

            self::assertResponseStatusCodeSame(404);
            self::assertSame('invitation-not-found', $problem['type'] ?? null);
        }
        self::assertSame(['pending'], array_column(TenancyRows::invitationsOf($this->tenant), 'status'));
    }

    public function testListsTheInvitationsNewestFirstWithTheirInvitersAndCursorsOfItsOwn(): void
    {
        $gone = Uuid::v4();
        StoredTenants::storeUser(self::getContainer(), $gone);
        $add = fn(int $guest): string => (string) StoredTenants::addInvitation(self::getContainer(), $this->tenant, 1 === $guest ? $gone : $this->owner, sprintf('guest-%d@example.com', $guest), InvitationToken::generate());
        $oldest = $add(1);
        $ids = array_reverse(array_map($add, range(2, ListInvitationsQueryHandler::PAGE_SIZE + 1)));

        $first = self::call($this->client, 'GET', $this->invitations(), $this->token);

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($first['items'] ?? null);
        self::assertSame($ids, array_column($first['items'], 'id'));
        self::assertIsArray($first['items'][0] ?? null);
        self::assertSame(['id', 'tenantId', 'email', 'status', 'inviterId', 'inviterName', 'inviterEmail', 'createdAt', 'expiresAt'], array_keys($first['items'][0]));
        self::assertSame([$this->owner->toRfc4122(), 'Alex Gardener'], [$first['items'][0]['inviterId'] ?? null, $first['items'][0]['inviterName'] ?? null]);
        self::assertNull($first['previous'] ?? null);
        self::assertIsString($first['next'] ?? null);
        $second = self::call($this->client, 'GET', $this->invitations() . '?cursor=' . $first['next'], $this->token);
        self::assertIsArray($second['items'] ?? null);
        self::assertSame([[$oldest, $gone->toRfc4122(), null, null]], array_map(static fn(mixed $item): array => is_array($item) ? [$item['id'] ?? '', $item['inviterId'] ?? '', $item['inviterName'] ?? null, $item['inviterEmail'] ?? null] : [], $second['items']));
        self::assertNull($second['next'] ?? null);
        self::assertIsString($second['previous'] ?? null);
        self::assertSame($first, self::call($this->client, 'GET', $this->invitations() . '?cursor=' . $second['previous'], $this->token));

        foreach ([IdCursor::after(RolesResource::LIST, Ulid::fromString($oldest)), 'nonsense'] as $cursor) {
            self::assertSame('cursor-invalid', self::call($this->client, 'GET', $this->invitations() . '?cursor=' . $cursor, $this->token)['type'] ?? null);
        }
    }

    public function testListsOnlyTheOpenOrTheClosedInvitationsAcrossTheirPages(): void
    {
        $add = fn(int $guest): string => (string) StoredTenants::addInvitation(self::getContainer(), $this->tenant, $this->owner, sprintf('guest-%d@example.com', $guest), InvitationToken::generate());
        $oldest = $add(0);
        $open = [$oldest, ...array_map($add, range(1, 25))];
        $revoked = $this->inviteId('revoked@example.com');
        $accepted = $this->inviteId('accepted@example.com');
        $open = [...$open, ...array_map($add, range(26, ListInvitationsQueryHandler::PAGE_SIZE))];
        TenancyRows::expireInvitation($oldest);
        self::call($this->client, 'POST', $this->invitations($revoked, '/revoke'), $this->token);
        $guest = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        self::startSession($this->client, $guest);
        self::call($this->client, 'POST', '/v1/me/accept-invitation', $guest, ['token' => array_last(InvitationEmailCommands::of($this->owner))['token'] ?? '']);
        self::assertResponseStatusCodeSame(200);

        $first = $this->listed('open');
        $second = $this->listed('open', $first['next']);
        self::assertSame(array_reverse($open), [...array_keys($first['statuses']), ...array_keys($second['statuses'])]);
        self::assertSame([$oldest => 'expired'], $second['statuses']);
        self::assertSame(['pending'], array_values(array_unique($first['statuses'])));
        self::assertNull($second['next']);
        self::assertSame($first, $this->listed('open', $second['previous']));
        self::assertSame(['statuses' => [$accepted => 'accepted', $revoked => 'revoked'], 'next' => null, 'previous' => null], $this->listed('closed'));

        $all = self::call($this->client, 'GET', $this->invitations(), $this->token);
        self::assertIsArray($all['items'] ?? null);
        $statuses = array_column($all['items'], 'status', 'id');
        self::assertSame(['accepted', 'revoked', 'pending'], [$statuses[$accepted] ?? null, $statuses[$revoked] ?? null, $statuses[$open[25]] ?? null], 'Without a state the list holds both.');

        foreach (['pending', ''] as $state) {
            $problem = self::call($this->client, 'GET', $this->invitations() . '?state=' . $state, $this->token);
            self::assertResponseStatusCodeSame(422);
            self::assertIsArray($problem['violations'] ?? null);
            self::assertSame(['state'], array_column($problem['violations'], 'propertyPath'));
        }
    }

    public function testTheAddressOfAMemberIsRefusedForANewInvitationAndForOneSentAgain(): void
    {
        $id = $this->inviteId('kim@example.com');
        $member = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email' => 'Kim@Example.com']);
        self::startSession($this->client, $member);
        $other = StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($member));
        self::call($this->client, 'POST', $this->invitations($id, '/resend'), $this->token);
        self::assertResponseStatusCodeSame(200);
        StoredTenants::addMember(self::getContainer(), $this->tenant, AuthorizationTuples::principalOf($member));
        self::startSession($this->client, $member);
        $rows = TenancyRows::invitationsOf($this->tenant);
        CapturedLog::clear();

        foreach ([[$this->invitations(), ['email' => 'KIM@example.com']], [$this->invitations($id, '/resend'), null]] as [$path, $body]) {
            $problem = self::call($this->client, 'POST', $path, $this->token, $body);

            self::assertResponseStatusCodeSame(409);
            self::assertSame(['type' => 'invitee-already-member', 'title' => 'Invitee already member', 'status' => 409, 'detail' => 'A member of the tenant has this address.'], $problem);
        }
        self::assertSame($rows, TenancyRows::invitationsOf($this->tenant));
        self::assertCount(2, InvitationEmailCommands::of($this->owner));
        self::assertStringNotContainsStringIgnoringCase('kim@example.com', implode("\n", array_map(static fn(array $record): string => 'debug' === ($record['level'] ?? null) ? '' : json_encode($record, JSON_THROW_ON_ERROR), CapturedLog::records())));

        self::call($this->client, 'POST', $this->invitations($id, '/revoke'), $this->token);
        self::assertResponseStatusCodeSame(200);
        self::call($this->client, 'DELETE', sprintf('/v1/tenants/%s/members/%s', $this->tenant, AuthorizationTuples::principalOf($member)->toRfc4122()), $this->token);
        self::assertResponseStatusCodeSame(204);
        $this->invite('kim@example.com');
        self::assertResponseStatusCodeSame(201);
        self::call($this->client, 'POST', sprintf('/v1/tenants/%s/invitations', $other), $member, ['email' => 'jo@example.com']);
        self::assertResponseStatusCodeSame(201);
    }

    public function testAUserOverTheLimitIsRefusedInEveryTenantWithTheTimeToWait(): void
    {
        $this->limit(perUser: 2);
        $id = $this->inviteId('jo@example.com');
        self::call($this->client, 'POST', $this->invitations($id, '/resend'), $this->token);
        self::assertResponseStatusCodeSame(200);
        $other = StoredTenants::create(self::getContainer(), owner: $this->owner);

        self::call($this->client, 'POST', $this->invitations($id, '/resend'), $this->token);
        $this->assertTooMany(3600);
        self::call($this->client, 'POST', sprintf('/v1/tenants/%s/invitations', $other), $this->token, ['email' => 'jo@example.com']);
        $this->assertTooMany(3600);

        self::assertCount(2, InvitationEmailCommands::of($this->owner));
        self::assertSame([], TenancyRows::invitationsOf($other));
        self::assertSame([2], array_column(TenancyRows::invitationsOf($this->tenant), 'version'));
        self::call($this->client, 'POST', $this->invitations($id, '/revoke'), $this->token);
        self::assertResponseStatusCodeSame(200);
    }

    public function testATenantOverTheLimitIsRefusedForEveryUserAndAnotherTenantIsNot(): void
    {
        $this->limit(perTenant: 1);
        $second = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        self::startSession($this->client, $second);
        StoredTenants::addOwner(self::getContainer(), $this->tenant, AuthorizationTuples::principalOf($second));
        $other = StoredTenants::create(self::getContainer(), owner: $this->owner);
        $this->inviteId('jo@example.com');

        self::call($this->client, 'POST', $this->invitations(), $second, ['email' => 'sam@example.com']);
        $this->assertTooMany(86400);

        self::assertCount(1, TenancyRows::invitationsOf($this->tenant));
        self::call($this->client, 'POST', sprintf('/v1/tenants/%s/invitations', $other), $this->token, ['email' => 'jo@example.com']);
        self::assertResponseStatusCodeSame(201);
    }

    public function testAnEmailThatTheTenantRefusesLeavesTheHourOfItsSenderAndNamesTheLongerWait(): void
    {
        $this->limit(perUser: 1, perTenant: 1);
        $first = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        self::startSession($this->client, $first);
        StoredTenants::addOwner(self::getContainer(), $this->tenant, AuthorizationTuples::principalOf($first));
        self::call($this->client, 'POST', $this->invitations(), $first, ['email' => 'jo@example.com']);
        self::assertResponseStatusCodeSame(201);
        $other = StoredTenants::create(self::getContainer(), owner: $this->owner);

        $this->invite('sam@example.com');
        $this->assertTooMany(86400);

        self::call($this->client, 'POST', sprintf('/v1/tenants/%s/invitations', $other), $this->token, ['email' => 'sam@example.com']);
        self::assertResponseStatusCodeSame(201);
        $this->invite('sam@example.com');
        $this->assertTooMany(86400);
    }

    public function testALimitOfZeroSendsNoEmail(): void
    {
        $this->limit(perUser: 0);

        $this->invite('jo@example.com');

        self::assertResponseStatusCodeSame(503);
        self::assertSame([], InvitationEmailCommands::of($this->owner));
    }

    public function testARefusedInvitationCountsNothing(): void
    {
        $this->limit(perUser: 2);
        $id = $this->inviteId('jo@example.com');

        $this->invite('jo@example.com');
        self::assertResponseStatusCodeSame(409);
        $this->invite('nobody');
        self::assertResponseStatusCodeSame(422);
        $member = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email' => 'kim@example.com']);
        StoredTenants::addMember(self::getContainer(), $this->tenant, AuthorizationTuples::principalOf($member));
        self::startSession($this->client, $member);
        $theirs = (string) StoredTenants::addInvitation(self::getContainer(), $this->tenant, $this->owner, 'kim@example.com', InvitationToken::generate());
        foreach ([[$this->invitations(), ['email' => 'kim@example.com']], [$this->invitations($theirs, '/resend'), null]] as [$path, $body]) {
            self::assertSame('invitee-already-member', self::call($this->client, 'POST', $path, $this->token, $body)['type'] ?? null);
        }

        self::call($this->client, 'POST', $this->invitations($id, '/resend'), $this->token);
        self::assertResponseStatusCodeSame(200);
    }

    public function testWithoutValkeyNoEmailIsSentAndEverythingElseWorks(): void
    {
        $id = $this->inviteId('jo@example.com');
        $_SERVER['REDIS_URL'] = $_ENV['REDIS_URL'] = 'redis://127.0.0.1:1';
        self::ensureKernelShutdown();
        $this->client = self::createClient();

        foreach ([[$this->invitations(), ['email' => 'sam@example.com']], [$this->invitations($id, '/resend'), null]] as [$path, $body]) {
            $problem = self::call($this->client, 'POST', $path, $this->token, $body);
            self::assertResponseStatusCodeSame(503);
            self::assertSame('service-unavailable', $problem['type'] ?? null);
        }
        self::assertCount(1, InvitationEmailCommands::of($this->owner));
        self::assertCount(1, TenancyRows::invitationsOf($this->tenant));
        self::call($this->client, 'GET', $this->invitations(), $this->token);
        self::assertResponseStatusCodeSame(200);
        self::call($this->client, 'POST', $this->invitations($id, '/revoke'), $this->token);
        self::assertResponseStatusCodeSame(200);
    }

    public function testNamesReachTheEmailWithoutControlCharactersAndTheInviterMayHaveNone(): void
    {
        $nameless = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        self::startSession($this->client, $nameless);
        $user = AuthorizationTuples::principalOf($nameless);
        $tenants = array_map(fn(string $name): Ulid => StoredTenants::create(self::getContainer(), owner: $user, name: $name), ["North\r\nplots\u{85}", "\x01"]);

        foreach ($tenants as $tenant) {
            self::call($this->client, 'POST', sprintf('/v1/tenants/%s/invitations', $tenant), $nameless, ['email' => 'jo@example.com']);
            self::assertResponseStatusCodeSame(201);
        }

        $emails = array_column(InvitationEmailCommands::of($user), 'data');
        self::assertSame(['North plots', (string) $tenants[1]], array_column($emails, 'tenantName'));
        self::assertSame([], array_column($emails, 'inviterName'));
    }

    public function testTheTokenIsInNoTableLogTraceEventAuditEntryOrAnswerAndTheAddressOnlyWhereItIsNeeded(): void
    {
        $logs = RecordedLogs::start();
        try {
            $answers = [];
            $id = $this->inviteId('jo.secret@example.com');
            $answers[] = (string) $this->client->getResponse();
            foreach (['/resend', '/revoke'] as $action) {
                self::call($this->client, 'POST', $this->invitations($id, $action), $this->token);
                self::assertResponseStatusCodeSame(200);
                $answers[] = (string) $this->client->getResponse();
            }
            self::call($this->client, 'GET', $this->invitations(), $this->token);
            $answers[] = (string) $this->client->getResponse();
            $exported = implode("\n", array_map(static fn($record): string => json_encode([$record->getBody(), $record->getAttributes()->toArray()], JSON_THROW_ON_ERROR), $logs->records()));
        } finally {
            $logs->stop();
        }

        $tables = TenancyRows::everything();
        $places = $tables + ['the log' => CapturedLog::output(), 'the exported log records' => $exported, 'the spans' => $this->recordedSpans()->dump(), 'the answers' => implode("\n", $answers)];
        self::assertStringContainsString('INSERT INTO outbox', $places['the log'], 'The log holds the statements with their parameters, at debug.');
        self::assertStringContainsString('invitation', $places['the spans']);
        $tokens = array_column(InvitationEmailCommands::of($this->owner), 'token');
        self::assertCount(2, $tokens);
        foreach ($tokens as $token) {
            foreach ($places as $name => $content) {
                self::assertStringNotContainsString($token, $content, $name);
            }
        }
        $invitations = $tables['invitation'] ?? '';
        self::assertStringContainsString(hash('sha256', $tokens[1]), $invitations);

        foreach (array_diff_key($tables, ['outbox' => null]) as $table => $rows) {
            self::assertStringNotContainsString('jo.secret@example.com', $rows, sprintf('The table %s keeps the address of a closed invitation.', $table));
        }
        self::assertStringNotContainsString('jo.secret@example.com', $places['the spans']);
        $audited = 0;
        foreach (TenancyRows::eventsOf($this->owner) as $event) {
            if ('notification.send-email.v1' !== $event['topic']) {
                self::assertStringNotContainsString('jo.secret@example.com', $event['payload'], $event['type']);
                self::assertStringNotContainsString(hash('sha256', $tokens[1]), $event['payload'], $event['type']);
            }
            $audited += str_contains($event['payload'], '"identity.invitation"') ? 1 : 0;
        }
        self::assertSame(4, $audited, 'The audit log gets the creation, the new link, the revocation and the read of the list.');
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<array-key, mixed>
     */
    private function invite(string $email, array $headers = []): array
    {
        return self::call($this->client, 'POST', $this->invitations(), $this->token, ['email' => $email], $headers);
    }

    /**
     * @param array<string, string> $headers
     */
    private function inviteId(string $email, array $headers = []): string
    {
        $invitation = $this->invite($email, $headers);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($invitation['id'] ?? null);

        return $invitation['id'];
    }

    private function invitations(?string $id = null, string $action = ''): string
    {
        return sprintf('/v1/tenants/%s/invitations', $this->tenant) . (null === $id ? '' : '/' . $id . $action);
    }

    /**
     * @return array{statuses: array<string, string>, next: string|null, previous: string|null} a page of the list, the statuses by the ids
     */
    private function listed(string $state, ?string $cursor = null): array
    {
        $page = self::call($this->client, 'GET', $this->invitations() . '?' . http_build_query(['state' => $state, 'cursor' => $cursor]), $this->token);
        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($page['items'] ?? null);
        $statuses = [];
        foreach ($page['items'] as $item) {
            self::assertIsArray($item);
            self::assertIsString($item['id'] ?? null);
            self::assertIsString($item['status'] ?? null);
            $statuses[$item['id']] = $item['status'];
        }
        $cursors = array_map(static fn(mixed $cursor): ?string => is_string($cursor) ? $cursor : null, [$page['next'] ?? null, $page['previous'] ?? null]);

        return ['statuses' => $statuses, 'next' => $cursors[0], 'previous' => $cursors[1]];
    }

    private function limit(int $perUser = 100, int $perTenant = 100): void
    {
        $_SERVER['INVITATION_EMAILS_PER_USER_AND_HOUR'] = $_ENV['INVITATION_EMAILS_PER_USER_AND_HOUR'] = (string) $perUser;
        $_SERVER['INVITATION_EMAILS_PER_TENANT_AND_DAY'] = $_ENV['INVITATION_EMAILS_PER_TENANT_AND_DAY'] = (string) $perTenant;
        self::ensureKernelShutdown();
        $this->client = self::createClient();
    }

    private function assertTooMany(int $window): void
    {
        self::assertResponseStatusCodeSame(429);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame('invitation-limit-reached', self::body($this->client)['type'] ?? null);
        $wait = (int) $this->client->getResponse()->headers->get('Retry-After');
        self::assertGreaterThan($window - 120, $wait);
        self::assertLessThanOrEqual($window + 1, $wait);
    }

    /**
     * The facts of the invitations on identity.events.v1, with their versions and data; an expiry is only a mark.
     *
     * @return list<array{string, int, array<array-key, mixed>}>
     */
    private function facts(): array
    {
        $facts = [];
        foreach (TenancyRows::eventsOf($this->owner, 'identity.events.v1') as $event) {
            $payload = json_decode($event['payload'], true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            self::assertIsArray($payload['data'] ?? null);
            if (isset($payload['data']['expiresAt'])) {
                $payload['data']['expiresAt'] = '…';
            }
            $facts[] = [$event['type'], $event['aggregate_version'], $payload['data']];
        }

        return $facts;
    }
}
