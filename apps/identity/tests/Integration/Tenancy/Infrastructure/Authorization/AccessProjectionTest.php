<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Authorization;

use GardenManager\Identity\Tenancy\Application\Command\SyncOrganizationAccessCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\SyncTenantAccessCommandHandler;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\OpenFgaTenancyAccess;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\AccessProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\AuthorizationStoreUnavailable;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\MembershipCreatedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OrganizationAdminGrantedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OrganizationAdminRevokedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OrganizationCreatedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxTenancyEvents;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\TenantCreatedProjector;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventDecoder;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\Consumer\EventProcessor;
use GardenManager\Platform\Messaging\Consumer\ProcessOutcome;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\Consumer\TransientFailure;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * The tuples that the commands of identity grant after their commit, and those that the projector of identity.events.v1
 * writes from the outbox when that write failed, against the OpenFGA of the test run and the test database.
 */
#[CoversClass(OpenFgaTenancyAccess::class)]
#[CoversClass(AccessProjector::class)]
#[CoversClass(OrganizationCreatedProjector::class)]
#[CoversClass(TenantCreatedProjector::class)]
#[CoversClass(MembershipCreatedProjector::class)]
#[CoversClass(OrganizationAdminGrantedProjector::class)]
#[CoversClass(OrganizationAdminRevokedProjector::class)]
#[CoversClass(SyncTenantAccessCommandHandler::class)]
#[CoversClass(SyncOrganizationAccessCommandHandler::class)]
final class AccessProjectionTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private const string UNREACHABLE = 'http://127.0.0.1:9';

    private ?string $apiUrl = null;

    protected function setUp(): void
    {
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        $this->reachOpenFga();
        parent::tearDown();
    }

    public function testTheCreatorOfATenantOwnsItRightAfterTheRequest(): void
    {
        $client = self::createClient();
        [$token, $user] = self::user();
        self::startSession($client, $token);
        $organization = self::createOrganization($client, $token);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($organization['id'] ?? null);

        $tenant = self::createTenant($client, $token, $organization['id']);

        self::assertResponseStatusCodeSame(201, 'The creator of the organization is its admin at once.');
        self::assertIsString($tenant['id'] ?? null);
        $tenantObject = 'tenant:' . $tenant['id'];
        self::assertSame([
            sprintf('%s#organization@organization:%s', $tenantObject, $organization['id']),
            sprintf('%s#owner@%s', $tenantObject, $user),
        ], TupleReads::of(self::getContainer(), $tenantObject));
        self::assertSame([sprintf('organization:%s#admin@%s', $organization['id'], $user)], TupleReads::of(self::getContainer(), 'organization:' . $organization['id']));

        $client->request('PATCH', '/v1/tenants/' . $tenant['id'], server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'CONTENT_TYPE' => 'application/merge-patch+json',
        ], content: '{"name":"South plots"}');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            ['check' => sprintf('%s#can_view_tenant@%s', $tenantObject, $user), 'consistency' => 'HIGHER_CONSISTENCY'],
            ['check' => sprintf('%s#can_manage_tenant@%s', $tenantObject, $user), 'consistency' => 'HIGHER_CONSISTENCY'],
        ], self::openFgaChecks(), 'The next checks of the creator read the datastore, which its own write changed.');
        self::assertSame([], CapturedLog::messages('warning'));
    }

    public function testASignUpGrantsTheAdminOfThePersonalOrganizationAndTheOwnerOfItsTenant(): void
    {
        $client = self::createClient();
        [$token, $user] = self::user();
        self::startSession($client, $token);

        [$organization, $tenant] = $this->signUp($client, $token);

        self::assertSame([sprintf('organization:%s#admin@%s', $organization, $user)], TupleReads::of(self::getContainer(), 'organization:' . $organization));
        self::assertSame([
            sprintf('tenant:%s#organization@organization:%s', $tenant, $organization),
            sprintf('tenant:%s#owner@%s', $tenant, $user),
        ], TupleReads::of(self::getContainer(), 'tenant:' . $tenant));
    }

    public function testAWriteThatFailsAfterTheCommitIsLoggedTheRequestSucceedsAndTheProjectorWritesIt(): void
    {
        $this->unreachOpenFga();
        $client = self::createClient();
        [$token, $user, $principalId] = self::user();
        self::startSession($client, $token);

        [$organization, $tenant] = $this->signUp($client, $token);

        self::assertSame(
            ['The access that a command granted was not written to OpenFGA; the projector of identity writes it from the outbox.'],
            CapturedLog::messages('warning'),
        );
        $this->reachOpenFga();
        self::ensureKernelShutdown();
        self::bootKernel();
        self::assertSame([], TupleReads::of(self::getContainer(), 'tenant:' . $tenant));
        self::assertFalse(TupleReads::holds(self::getContainer(), $user, 'owner', 'tenant:' . $tenant));

        $outcomes = array_map($this->consume(...), self::recordsOf($principalId));

        self::assertSame([ProcessOutcome::Handled, ProcessOutcome::Handled, ProcessOutcome::Handled], $outcomes);
        self::assertTrue(TupleReads::holds(self::getContainer(), $user, 'owner', 'tenant:' . $tenant));
        self::assertTrue(TupleReads::holds(self::getContainer(), $user, 'admin', 'organization:' . $organization));
        self::assertTrue(TupleReads::holds(self::getContainer(), 'organization:' . $organization, 'organization', 'tenant:' . $tenant));
    }

    public function testAnEventConsumedAgainLeavesEachTupleOnceAndNoError(): void
    {
        $client = self::createClient();
        [$token, $user, $principalId] = self::user();
        self::startSession($client, $token);
        [$organization, $tenant] = $this->signUp($client, $token);
        $records = self::recordsOf($principalId);
        $expected = [
            sprintf('tenant:%s#organization@organization:%s', $tenant, $organization),
            sprintf('tenant:%s#owner@%s', $tenant, $user),
        ];

        self::assertSame([ProcessOutcome::Handled, ProcessOutcome::Handled, ProcessOutcome::Handled], array_map($this->consume(...), $records));
        self::assertSame([ProcessOutcome::HeldByInbox, ProcessOutcome::HeldByInbox, ProcessOutcome::HeldByInbox], array_map($this->consume(...), $records));
        TenancyRows::forgetInbox(...array_map(self::eventId(...), $records));
        self::assertSame([ProcessOutcome::Handled, ProcessOutcome::Handled, ProcessOutcome::Handled], array_map($this->consume(...), $records));

        self::assertSame($expected, TupleReads::of(self::getContainer(), 'tenant:' . $tenant));
        self::assertSame([sprintf('organization:%s#admin@%s', $organization, $user)], TupleReads::of(self::getContainer(), 'organization:' . $organization));
        self::assertSame([], CapturedLog::messages('warning'));
        self::assertSame([], CapturedLog::messages('error'));
    }

    public function testALateEventGrantsNothingThatTheRowsNoLongerGrant(): void
    {
        $client = self::createClient();
        [$token, $user, $principalId] = self::user();
        self::startSession($client, $token);
        [$organization, $tenant] = $this->signUp($client, $token);
        TenancyRows::removeMembership(Ulid::fromString($tenant)->toRfc4122(), $principalId->toRfc4122());
        $membershipCreated = array_values(array_filter(self::recordsOf($principalId), static fn(Record $record): bool => str_contains((string) $record->value, OutboxTenancyEvents::MEMBERSHIP_CREATED)));
        self::assertCount(1, $membershipCreated);

        self::assertSame(ProcessOutcome::Handled, $this->consume($membershipCreated[0]));

        self::assertSame([sprintf('tenant:%s#organization@organization:%s', $tenant, $organization)], TupleReads::of(self::getContainer(), 'tenant:' . $tenant));
        self::assertFalse(TupleReads::holds(self::getContainer(), $user, 'owner', 'tenant:' . $tenant));
        self::assertSame(
            [sprintf('The authorization tuples of tenant %s were repaired: 0 written and 1 deleted.', $tenant)],
            array_values(array_filter(CapturedLog::messages('info'), static fn(string $message): bool => str_starts_with($message, 'The authorization tuples of'))),
        );
    }

    public function testAnOpenFgaThatDoesNotAnswerIsATransientFailureThatClaimsNothing(): void
    {
        $client = self::createClient();
        [$token, , $principalId] = self::user();
        self::startSession($client, $token);
        $this->signUp($client, $token);
        [, $tenantCreated] = self::recordsOf($principalId) + [null, null];
        self::assertInstanceOf(Record::class, $tenantCreated);
        $this->unreachOpenFga();
        self::ensureKernelShutdown();
        self::bootKernel();

        $failure = null;
        try {
            $this->consume($tenantCreated);
        } catch (Throwable $exception) {
            $failure = $exception;
        }

        self::assertInstanceOf(AuthorizationStoreUnavailable::class, $failure);
        self::assertContains(TransientFailure::class, class_implements($failure));
        $this->reachOpenFga();
        self::ensureKernelShutdown();
        self::bootKernel();
        self::assertSame(ProcessOutcome::Handled, $this->consume($tenantCreated), 'The failed attempt left no claim in the inbox.');
    }

    public function testEachFactOfTheTenancyModuleHasItsProjector(): void
    {
        self::bootKernel();
        $handlers = self::getContainer()->get(EventHandlers::class);
        self::assertInstanceOf(EventHandlers::class, $handlers);

        self::assertInstanceOf(OrganizationCreatedProjector::class, $handlers->for(OutboxTenancyEvents::ORGANIZATION_CREATED));
        self::assertInstanceOf(TenantCreatedProjector::class, $handlers->for(OutboxTenancyEvents::TENANT_CREATED));
        self::assertInstanceOf(MembershipCreatedProjector::class, $handlers->for(OutboxTenancyEvents::MEMBERSHIP_CREATED));
        self::assertInstanceOf(OrganizationAdminGrantedProjector::class, $handlers->for(OutboxTenancyEvents::ORGANIZATION_ADMIN_GRANTED));
        self::assertInstanceOf(OrganizationAdminRevokedProjector::class, $handlers->for(OutboxTenancyEvents::ORGANIZATION_ADMIN_REVOKED));
    }

    public function testTheEventsOfAGrantedAndARevokedAdminMakeTheTuplesOfTheOrganizationWhatItsAdminsGrant(): void
    {
        $client = self::createClient();
        [$token, $user, $principalId] = self::user();
        [$otherToken, $other] = self::user();
        self::startSession($client, $token);
        self::startSession($client, $otherToken);
        [$organization] = $this->signUp($client, $token);
        $admin = sprintf('/v1/organizations/%s/admins/%s', $organization, substr($other, strlen('user:')));
        $tuple = new TupleKey($other, 'admin', 'organization:' . $organization);
        $openFga = self::getContainer()->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $openFga);

        self::call($client, 'PUT', $admin, $token);
        self::assertResponseStatusCodeSame(204);
        $openFga->write(deletes: [$tuple]);
        $granted = array_values(array_filter(self::recordsOf($principalId), static fn(Record $record): bool => str_contains((string) $record->value, OutboxTenancyEvents::ORGANIZATION_ADMIN_GRANTED)));
        self::assertCount(1, $granted);
        self::assertSame(ProcessOutcome::Handled, $this->consume($granted[0]));
        self::assertTrue(TupleReads::holds(self::getContainer(), $other, 'admin', 'organization:' . $organization), 'The projector wrote the access that a failed write left missing.');

        self::call($client, 'DELETE', $admin, $token);
        self::assertResponseStatusCodeSame(204);
        $openFga->write([$tuple]);
        $revoked = array_values(array_filter(self::recordsOf($principalId), static fn(Record $record): bool => str_contains((string) $record->value, OutboxTenancyEvents::ORGANIZATION_ADMIN_REVOKED)));
        self::assertCount(1, $revoked);
        self::assertSame(ProcessOutcome::Handled, $this->consume($revoked[0]));

        self::assertSame([sprintf('organization:%s#admin@%s', $organization, $user)], TupleReads::of(self::getContainer(), 'organization:' . $organization));
    }

    /**
     * @return array{string, string} the ids of the personal organization and its tenant
     */
    private function signUp(KernelBrowser $client, string $token): array
    {
        $organization = self::call($client, 'POST', '/v1/me/sign-up', $token);
        self::assertResponseStatusCodeSame(200);
        self::assertIsString($organization['id'] ?? null);
        $tenants = TenancyRows::tenantsOf(Ulid::fromString($organization['id'])->toRfc4122());
        self::assertCount(1, $tenants);

        return [$organization['id'], Ulid::fromString($tenants[0]['tenant_id'])->toBase32()];
    }

    private function consume(Record $record): ProcessOutcome
    {
        $context = self::getContainer()->get(TenantContext::class);
        self::assertInstanceOf(TenantContext::class, $context);
        $context->reset();
        $decoder = self::getContainer()->get(EventDecoder::class);
        $handlers = self::getContainer()->get(EventHandlers::class);
        $processor = self::getContainer()->get(EventProcessor::class);
        self::assertInstanceOf(EventDecoder::class, $decoder);
        self::assertInstanceOf(EventHandlers::class, $handlers);
        self::assertInstanceOf(EventProcessor::class, $processor);
        $event = $decoder->decode($record);
        self::assertInstanceOf(ConsumedEvent::class, $event);
        $handler = $handlers->for($event->type);
        self::assertInstanceOf(EventHandler::class, $handler);

        return $processor->process($event, $handler);
    }

    /**
     * The events of the outbox whose actor is the user, as the relay publishes them.
     *
     * @return list<Record>
     */
    private static function recordsOf(Uuid $principalId): array
    {
        $records = [];
        foreach (TenancyRows::eventsOf($principalId, 'identity.events.v1') as $offset => $event) {
            $records[] = new Record($event['topic'], 0, $offset, $event['aggregateid'], $event['payload'], ['traceparent' => $event['traceparent']]);
        }

        return $records;
    }

    private static function eventId(Record $record): string
    {
        $event = json_decode((string) $record->value, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($event);
        self::assertIsString($event['id'] ?? null);

        return Ulid::fromString($event['id'])->toRfc4122();
    }

    /**
     * @return array{string, string, Uuid} an access token of a new user with a verified email, the user as a tuple
     *                                     names it, and its principal id
     */
    private static function user(): array
    {
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Jo Example', 'email' => 'jo@example.com', 'email_verified' => true]);
        $principalId = AuthorizationTuples::principalOf($token);

        return [$token, 'user:' . $principalId->toRfc4122(), $principalId];
    }

    private function unreachOpenFga(): void
    {
        $apiUrl = $_SERVER['OPENFGA_API_URL'] ?? null;
        self::assertIsString($apiUrl);
        $this->apiUrl ??= $apiUrl;
        $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = self::UNREACHABLE;
    }

    private function reachOpenFga(): void
    {
        if (null !== $this->apiUrl) {
            $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = $this->apiUrl;
        }
    }
}
