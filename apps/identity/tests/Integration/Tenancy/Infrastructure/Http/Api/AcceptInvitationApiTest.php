<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\Command\AcceptInvitationCommandHandler;
use GardenManager\Identity\Tenancy\Application\Query\FindInvitationTenantQueryHandler;
use GardenManager\Identity\Tenancy\Application\Query\GetPresentedInvitationQueryHandler;
use GardenManager\Identity\Tenancy\Application\View\PresentedInvitationView;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\AcceptInvitationProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\PreviewInvitationProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxTenancyEvents;
use GardenManager\Identity\Tenancy\Infrastructure\Tenancy\InvitedTenant;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\InvitationEmailCommands;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Identity\User\Application\Query\GetUserNameQueryHandler;
use GardenManager\Platform\Audit\AccessAuditEmitter;
use GardenManager\Platform\Audit\AuditEmitter;
use GardenManager\Platform\Audit\Read\AuditedRead;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedLogs;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use stdClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Presenting the token of an invitation through the API, against the OpenFGA and the database of the test run: an
 * owner invites jo@example.com, and a guest whose account has another address presents the token.
 */
#[CoversClass(PreviewInvitationProcessor::class)]
#[CoversClass(AcceptInvitationProcessor::class)]
#[CoversClass(InvitedTenant::class)]
#[CoversClass(FindInvitationTenantQueryHandler::class)]
#[CoversClass(GetPresentedInvitationQueryHandler::class)]
#[CoversClass(PresentedInvitationView::class)]
#[CoversClass(GetUserNameQueryHandler::class)]
#[CoversClass(AcceptInvitationCommandHandler::class)]
final class AcceptInvitationApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private const string PREVIEW = '/v1/me/preview-invitation';
    private const string ACCEPT = '/v1/me/accept-invitation';

    private KernelBrowser $client;
    private string $ownerToken;
    private Uuid $owner;
    private string $guestToken;
    private Uuid $guest;
    private Ulid $tenant;

    protected function setUp(): void
    {
        CapturedLog::clear();
        $this->client = self::createClient();
        $this->ownerToken = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Alex Gardener']);
        $this->owner = AuthorizationTuples::principalOf($this->ownerToken);
        $this->tenant = StoredTenants::create(self::getContainer(), owner: $this->owner, name: 'North plots');
        self::startSession($this->client, $this->ownerToken);
        [$this->guestToken, $this->guest] = $this->guest('sam@example.net');
    }

    public function testShowsWhatTheTokenInvitesToAndChangesNothingButTheRecordOfTheRead(): void
    {
        $token = $this->invite();
        $rows = TenancyRows::everything();

        $preview = $this->present(self::PREVIEW, $token);

        self::assertResponseStatusCodeSame(200);
        self::assertIsString($preview['expiresAt'] ?? null);
        self::assertGreaterThan(time() + 6 * 86400, strtotime($preview['expiresAt']));
        unset($preview['expiresAt']);
        self::assertSame(['tenantId' => (string) $this->tenant, 'tenantName' => 'North plots', 'inviterName' => 'Alex Gardener', 'member' => false], $preview);
        self::assertSame(array_diff_key($rows, ['outbox' => true]), array_diff_key(TenancyRows::everything(), ['outbox' => true]));
        self::assertStringNotContainsString('jo@example.com', (string) $this->client->getResponse()->getContent());
    }

    public function testThePreviewIsASensitiveReadInTheTenantOfTheInvitationByTheGuest(): void
    {
        $token = $this->invite();
        $invitation = $this->latestInvitation();

        $this->present(self::PREVIEW, $token);
        $this->assertRefused(InvitationToken::generate()->reveal(), 'invitation-not-found', 404);

        $events = TenancyRows::eventsOf($this->guest, tenantId: $this->tenant);
        self::assertSame([[AuditedRead::TYPE, $this->tenant->toRfc4122()]], array_map(static fn(array $event): array => [$event['type'], $event['tenant_id']], $events));
        $id = Ulid::fromString($invitation)->toRfc4122();
        self::assertEquals(
            (object) ['tier' => 'sensitive', 'route' => 'preview_invitation', 'resourceType' => 'identity.invitation', 'resourceId' => $id, 'filter' => new stdClass(), 'count' => 1, 'ids' => [$id]],
            self::data(self::event($events, AuditedRead::TYPE)),
        );
        self::assertStringNotContainsString($token, implode('', array_column($events, 'payload')));
    }

    public function testAPreviewWhoseRecordCannotBeWrittenShowsNothingOfTheInvitation(): void
    {
        $token = $this->invite();

        TenancyRows::withoutOutboxRows(function () use ($token): void {
            $this->present(self::PREVIEW, $token);

            self::assertResponseStatusCodeSame(500);
            $answer = (string) $this->client->getResponse()->getContent();
            self::assertStringNotContainsString('North plots', $answer);
            self::assertStringNotContainsString('Alex Gardener', $answer);
        });

        self::assertSame([], TenancyRows::eventsOf($this->guest, tenantId: $this->tenant));
    }

    public function testAPrincipalWithAnotherAddressBecomesAMemberAndEntersTheTenantAtOnce(): void
    {
        $token = $this->invite();

        $accepted = $this->present(self::ACCEPT, $token);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['tenantId' => (string) $this->tenant], $accepted);
        self::assertSame(
            [['user_id' => $this->owner->toRfc4122(), 'role' => 'owner'], ['user_id' => $this->guest->toRfc4122(), 'role' => 'member']],
            TenancyRows::membershipsOf($this->tenant->toRfc4122()),
        );
        self::assertSame([[null, 'accepted', 2]], array_map(static fn(array $row): array => [$row['email'], $row['status'], $row['version']], TenancyRows::invitationsOf($this->tenant)));
        self::assertTrue(TupleReads::holds(self::getContainer(), 'user:' . $this->guest->toRfc4122(), 'member', 'tenant:' . $this->tenant));

        $permissions = self::call($this->client, 'GET', sprintf('/v1/tenants/%s/me/permissions', $this->tenant), $this->guestToken);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['can_view_tenant'], $permissions['permissions'] ?? null);
        $tenants = self::call($this->client, 'GET', '/v1/me/tenants', $this->guestToken);
        self::assertSame([['id' => (string) $this->tenant, 'name' => 'North plots', 'status' => 'active', 'access' => 'member']], $tenants['items'] ?? null);
    }

    public function testAnAcceptanceWritesTheMembershipTheInvitationAndTheGrantInTheTenantAsTheGuest(): void
    {
        $token = $this->invite();
        $this->present(self::ACCEPT, $token);

        $events = TenancyRows::eventsOf($this->guest, tenantId: $this->tenant);
        foreach ($events as $event) {
            self::assertSame($this->tenant->toRfc4122(), $event['tenant_id']);
            $payload = json_decode($event['payload'], flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $payload);
            new EventContract(dirname(__DIR__, 8) . '/contracts/events', $event['type'])->assertProduced($payload);
        }
        self::assertSame(
            [
                OutboxTenancyEvents::MEMBERSHIP_CREATED => 1,
                OutboxTenancyEvents::INVITATION_ACCEPTED => 1,
                AccessAuditEmitter::PERMISSION_CHANGED => 1,
                AuditEmitter::TYPE => 2,
            ],
            array_count_values(array_column($events, 'type')),
        );
        $membership = self::event($events, OutboxTenancyEvents::MEMBERSHIP_CREATED);
        $invitation = self::event($events, OutboxTenancyEvents::INVITATION_ACCEPTED);
        self::assertEquals((object) ['userId' => $this->guest->toRfc4122(), 'role' => 'member'], self::data($membership));
        self::assertEquals((object) ['inviterId' => $this->owner->toRfc4122(), 'membershipId' => Ulid::fromString($membership['aggregateid'])->toBase32()], self::data($invitation));
        self::assertSame(2, $invitation['aggregate_version']);
        $grant = self::data(self::event($events, AccessAuditEmitter::PERMISSION_CHANGED));
        self::assertSame(['grant', 'member', 'user:' . $this->guest->toRfc4122(), 'tenant:' . $this->tenant], [$grant->change ?? null, $grant->relation ?? null, $grant->subject ?? null, $grant->object ?? null]);
    }

    public function testASecondAcceptWithTheSameTokenIsGoneForEveryoneAndCreatesNothing(): void
    {
        $token = $this->invite();
        $this->present(self::ACCEPT, $token);
        self::assertResponseStatusCodeSame(200);
        [$otherToken] = $this->guest('kim@example.net');
        $rows = TenancyRows::everything();

        foreach ([$this->guestToken, $otherToken] as $principal) {
            $this->assertRefused($token, 'invitation-already-accepted', 410, $principal);
        }

        self::assertSame($rows, TenancyRows::everything());
    }

    public function testAnExpiredARevokedAReplacedAndAnUnknownTokenEachHaveTheirOwnProblem(): void
    {
        $expired = $this->invite('expired@example.com');
        TenancyRows::expireInvitation($this->latestInvitation());
        $revoked = $this->invite('revoked@example.com');
        self::call($this->client, 'POST', $this->invitations($this->latestInvitation() . '/revoke'), $this->ownerToken);
        $replaced = $this->invite('replaced@example.com');
        self::call($this->client, 'POST', $this->invitations($this->latestInvitation() . '/resend'), $this->ownerToken);
        self::assertResponseStatusCodeSame(200);

        $this->assertRefused($expired, 'invitation-expired', 410);
        $this->assertRefused($revoked, 'invitation-revoked', 410);
        $this->assertRefused($replaced, 'invitation-not-found', 404);
        $this->assertRefused(InvitationToken::generate()->reveal(), 'invitation-not-found', 404);

        self::assertCount(1, TenancyRows::membershipsOf($this->tenant->toRfc4122()));
    }

    public function testARequestWithoutATokenIsAValidationProblemThatNamesIt(): void
    {
        foreach ([self::PREVIEW, self::ACCEPT] as $path) {
            foreach ([['invitationToken' => $this->invite(uniqid('jo-') . '@example.com')], ['token' => '']] as $body) {
                $problem = self::call($this->client, 'POST', $path, $this->guestToken, $body);

                self::assertResponseStatusCodeSame(422, $path);
                self::assertSame('validation-failed', $problem['type'] ?? null);
                self::assertIsArray($problem['violations'] ?? null);
                self::assertSame(['token'], array_column($problem['violations'], 'propertyPath'));
            }
        }
    }

    public function testAMemberSeesThatTheyAreOneAndLeavesTheInvitationToSomeoneElse(): void
    {
        $token = $this->invite();

        self::assertTrue($this->present(self::PREVIEW, $token, $this->ownerToken)['member'] ?? null);
        self::assertSame('already-member', $this->present(self::ACCEPT, $token, $this->ownerToken)['type'] ?? null);
        self::assertResponseStatusCodeSame(409);

        self::assertSame(['pending'], array_column(TenancyRows::invitationsOf($this->tenant), 'status'));
        $this->present(self::ACCEPT, $token);
        self::assertResponseStatusCodeSame(200);
    }

    public function testAnAdminOfTheOrganizationWithoutAMembershipMayAccept(): void
    {
        $organization = StoredTenants::organization(self::getContainer(), $this->guest);
        $this->tenant = StoredTenants::create(self::getContainer(), owner: $this->owner, organizationId: $organization);
        $token = $this->invite();

        self::assertFalse($this->present(self::PREVIEW, $token)['member'] ?? null);
        $this->present(self::ACCEPT, $token);

        self::assertResponseStatusCodeSame(200);
        self::assertContains(['user_id' => $this->guest->toRfc4122(), 'role' => 'member'], TenancyRows::membershipsOf($this->tenant->toRfc4122()));
    }

    #[TestWith([TenantStatus::Suspended, 'tenant-suspended', 403])]
    #[TestWith([TenantStatus::Deleting, 'tenant-deleting', 410])]
    public function testATenantThatIsNotActiveTakesNoMember(TenantStatus $status, string $type, int $code): void
    {
        $tenant = StoredTenants::create(self::getContainer(), $status, $this->owner);
        $token = InvitationToken::generate();
        StoredTenants::addInvitation(self::getContainer(), $tenant, $this->owner, 'jo@example.com', $token);

        $this->assertRefused($token->reveal(), $type, $code);

        self::assertCount(1, TenancyRows::membershipsOf($tenant->toRfc4122()));
        self::assertSame(['pending'], array_column(TenancyRows::invitationsOf($tenant), 'status'));
    }

    public function testNeedsALoginAndTheUserRecordOfTheLoginHook(): void
    {
        $token = $this->invite();

        foreach ([self::PREVIEW, self::ACCEPT] as $path) {
            self::call($this->client, 'POST', $path, null, ['token' => $token]);
            self::assertResponseStatusCodeSame(401);
        }
        $this->assertRefused($token, 'user-not-found', 404, StubOidcProvider::accessToken(Uuid::v4()->toRfc4122()));
    }

    public function testTheTokenIsInNoTableLogTraceEventAuditEntryOrAnswer(): void
    {
        $token = $this->invite();
        $logs = RecordedLogs::start();
        try {
            $answers = '';
            foreach ([self::PREVIEW, self::ACCEPT, self::ACCEPT] as $path) {
                $this->present($path, $token);
                $answers .= $this->client->getResponse();
            }
            self::call($this->client, 'POST', self::ACCEPT, $this->guestToken, ['token' => [$token]]);
            self::assertResponseStatusCodeSame(400);
            $answers .= $this->client->getResponse();
            $exported = implode("\n", array_map(static fn($record): string => json_encode([$record->getBody(), $record->getAttributes()->toArray()], JSON_THROW_ON_ERROR), $logs->records()));
        } finally {
            $logs->stop();
        }

        $places = TenancyRows::everything() + ['the log' => CapturedLog::output(), 'the exported log records' => $exported, 'the spans' => $this->recordedSpans()->dump(), 'the answers' => $answers];
        self::assertStringContainsString('invitation-already-accepted', $places['the log']);
        self::assertStringContainsString('accept-invitation', $places['the spans']);
        foreach ($places as $name => $content) {
            self::assertStringNotContainsString($token, $content, $name);
        }
        foreach (TenancyRows::eventsOf($this->guest, tenantId: $this->tenant) as $event) {
            self::assertStringNotContainsString(hash('sha256', $token), $event['payload'], $event['type']);
            self::assertStringNotContainsString('jo@example.com', $event['payload'], $event['type']);
        }
    }

    private function assertRefused(string $token, string $type, int $status, ?string $principal = null): void
    {
        foreach ([self::PREVIEW, self::ACCEPT] as $path) {
            $problem = $this->present($path, $token, $principal);

            self::assertResponseStatusCodeSame($status, $path);
            self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
            self::assertSame($type, $problem['type'] ?? null, $path);
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private function present(string $path, string $token, ?string $principal = null): array
    {
        return self::call($this->client, 'POST', $path, $principal ?? $this->guestToken, ['token' => $token]);
    }

    /**
     * Invites the address and returns the token of the email.
     */
    private function invite(string $email = 'jo@example.com'): string
    {
        self::call($this->client, 'POST', $this->invitations(), $this->ownerToken, ['email' => $email]);
        self::assertResponseStatusCodeSame(201);

        return array_last(InvitationEmailCommands::of($this->owner))['token'] ?? self::fail('No email was asked for.');
    }

    private function latestInvitation(): string
    {
        $row = array_last(TenancyRows::invitationsOf($this->tenant)) ?? self::fail('The tenant has no invitation.');

        return Ulid::fromString($row['id'])->toBase32();
    }

    private function invitations(string $path = ''): string
    {
        return sprintf('/v1/tenants/%s/invitations', $this->tenant) . ('' === $path ? '' : '/' . $path);
    }

    /**
     * @return array{string, Uuid} the access token and the principal id of a user with a user record
     */
    private function guest(string $email): array
    {
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email' => $email, 'email_verified' => true]);
        self::startSession($this->client, $token);

        return [$token, AuthorizationTuples::principalOf($token)];
    }

    /**
     * @param list<array{type: string, aggregateid: string, aggregate_version: int, payload: string, ...}> $events
     *
     * @return array{type: string, aggregateid: string, aggregate_version: int, payload: string, ...}
     */
    private static function event(array $events, string $type): array
    {
        return array_find($events, static fn(array $event): bool => $event['type'] === $type) ?? self::fail(sprintf('No event %s was written.', $type));
    }

    /**
     * @param array{payload: string, ...} $event
     */
    private static function data(array $event): stdClass
    {
        $payload = json_decode($event['payload'], flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $payload);
        self::assertInstanceOf(stdClass::class, $payload->data ?? null);

        return $payload->data;
    }
}
