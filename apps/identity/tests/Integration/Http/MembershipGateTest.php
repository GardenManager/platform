<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\Command\RemoveMemberCommand;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Authz\Membership\CheckedTenantMembership;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\Testing\AuthorizationModel;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use GardenManager\Platform\Tenancy\Http\TenantResolver;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The membership gate of the API against the OpenFGA of the test run, in front of the tenancy probe of the test
 * environment and the rename of a tenant.
 */
#[CoversClass(TenantResolver::class)]
#[CoversClass(CheckedTenantMembership::class)]
final class MembershipGateTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    /** The time OpenFGA keeps the answer of a Check in its caches, in seconds. */
    private const int CACHE_WINDOW = 10;

    private KernelBrowser $client;
    private string $token;
    private Uuid $principal;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        $this->principal = AuthorizationTuples::principalOf($this->token);
        CapturedLog::clear();
    }

    public function testTheGateChecksARelationOfTheTenantInTheModel(): void
    {
        self::assertTrue(AuthorizationModel::fromFile(self::model())->defines(CheckedTenantMembership::OBJECT_TYPE, CheckedTenantMembership::RELATION));
    }

    public function testAMemberEntersTheTenantAndANonMemberGetsTheProblemOfTheGate(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: $this->principal);
        $stranger = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());

        self::assertSame(['tenantId' => (string) $tenant], self::call($this->client, 'GET', self::probe($tenant), $this->token));
        $problem = self::call($this->client, 'GET', self::probe($tenant), $stranger);

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(['type' => 'tenant-access-revoked', 'title' => 'Tenant access revoked', 'status' => 403, 'detail' => 'You are no member of this tenant.'], $problem);
        self::assertSame([sprintf('tenant:%s#can_view_tenant@user:%s', $tenant, AuthorizationTuples::principalOf($stranger)->toRfc4122())], array_column(self::openFgaChecks(), 'check'));
    }

    public function testAnUnknownTenantAnswersAsATenantOfOthers(): void
    {
        $others = StoredTenants::create(self::getContainer(), owner: Uuid::v4());

        $this->client->request('GET', self::probe($others), server: self::headers($this->token));
        $ofOthers = $this->client->getResponse();
        $this->client->request('GET', self::probe(new Ulid()), server: self::headers($this->token));
        $unknown = $this->client->getResponse();

        self::assertSame(403, $ofOthers->getStatusCode());
        self::assertSame($ofOthers->getStatusCode(), $unknown->getStatusCode());
        self::assertSame($ofOthers->getContent(), $unknown->getContent());
        self::assertSame($ofOthers->headers->get('Content-Type'), $unknown->headers->get('Content-Type'));
    }

    public function testARefusedRequestReadsWhetherThePrincipalBelongsToTheTenantAndRecordsItsDenialAndLogsItsTenantAndPrincipal(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: Uuid::v4());
        CapturedLog::clear();

        $this->client->request('PATCH', '/v1/tenants/' . $tenant, server: [
            ...self::headers($this->token),
            'CONTENT_TYPE' => 'application/merge-patch+json',
        ], content: '{"name":"South plots"}');

        self::assertResponseStatusCodeSame(403);
        $statements = [];
        foreach (CapturedLog::records() as $record) {
            $context = $record['context'] ?? null;
            if ('doctrine' === ($record['channel'] ?? null) && is_array($context) && is_string($context['sql'] ?? null)) {
                $statements[] = 1 === preg_match('/^SELECT .* FROM (\w+)/', $context['sql'], $match) ? 'SELECT ' . $match[1] : strtok($context['sql'], '(');
            }
        }
        self::assertSame(
            [
                ...['SELECT set_config', 'SET TRANSACTION READ ONLY', 'SELECT tenant', 'SELECT membership', 'SELECT organization_admin'],
                ...['SELECT set_config', 'SAVEPOINT DOCTRINE_2', 'INSERT INTO outbox ', 'RELEASE SAVEPOINT DOCTRINE_2'],
            ],
            $statements,
            'The refused request read only whether its principal belongs to the tenant, and wrote only the record of its denial, each in a transaction of its own.',
        );
        $refusals = array_values(array_filter(CapturedLog::records(), static fn(array $record): bool => is_array($record['context'] ?? null) && 'tenant-access-revoked' === ($record['context']['problem_type'] ?? null)));
        self::assertCount(1, $refusals);
        self::assertSame(
            ['warning', (string) $tenant, $this->principal->toRfc4122()],
            [$refusals[0]['level'] ?? null, $refusals[0]['tenant_id'] ?? null, $refusals[0]['principal_id'] ?? null],
        );
    }

    public function testAMemberStartsATransactionPastTheGate(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: $this->principal);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $connection->close();

        self::call($this->client, 'GET', self::probe($tenant), $this->token);

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($connection->isConnected());
    }

    public function testARemovedMemberIsRefusedAtTheNextRequest(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: $this->principal);
        $other = Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), Uuid::v4()->toRfc4122());
        StoredTenants::addOwner(self::getContainer(), $tenant, $other);
        self::call($this->client, 'GET', self::probe($tenant), $this->token);
        self::assertResponseStatusCodeSame(200);

        $this->removeMembership($tenant, $this->principal, $other);
        $problem = self::call($this->client, 'GET', self::probe($tenant), $this->token);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('tenant-access-revoked', $problem['type'] ?? null);
        self::assertSame(
            [['check' => sprintf('tenant:%s#can_view_tenant@user:%s', $tenant, $this->principal->toRfc4122()), 'consistency' => 'HIGHER_CONSISTENCY']],
            self::openFgaChecks(),
            'The revocation names the removed user, whose checks read the datastore for a while.',
        );
    }

    public function testAMemberWhoseTupleOtherCodeDeletedIsRefusedWithinTheCacheWindow(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: $this->principal);
        foreach (['HIGHER_CONSISTENCY', 'MINIMIZE_LATENCY'] as $consistency) {
            self::call($this->client, 'GET', self::probe($tenant), $this->token);
            self::assertResponseStatusCodeSame(200);
            self::assertSame([$consistency], array_column(self::openFgaChecks(), 'consistency'));
        }

        $this->deleteOwnerTuple($tenant);
        $deleted = microtime(true);
        $consistencies = [];
        do {
            self::call($this->client, 'GET', self::probe($tenant), $this->token);
            foreach (self::openFgaChecks() as $check) {
                $consistencies[] = is_string($check['consistency']) ? $check['consistency'] : '';
            }
            $refused = 403 === $this->client->getResponse()->getStatusCode();
            if (!$refused) {
                usleep(250_000);
            }
        } while (!$refused && microtime(true) - $deleted < self::CACHE_WINDOW + 1);

        self::assertTrue($refused, sprintf('The request is refused within %d s of the deletion.', self::CACHE_WINDOW));
        self::assertLessThanOrEqual(self::CACHE_WINDOW, microtime(true) - $deleted);
        self::assertSame(['MINIMIZE_LATENCY'], array_values(array_unique($consistencies)));
    }

    public function testAMemberWhoseTupleOtherCodeDeletedIsRefusedAtOnceAfterSwitchingTenant(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: $this->principal);
        $other = StoredTenants::create(self::getContainer(), owner: $this->principal);
        foreach ([$tenant, $tenant, $other] as $entered) {
            self::call($this->client, 'GET', self::probe($entered), $this->token);
            self::assertResponseStatusCodeSame(200);
        }

        $this->deleteOwnerTuple($tenant);
        $problem = self::call($this->client, 'GET', self::probe($tenant), $this->token);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('tenant-access-revoked', $problem['type'] ?? null);
        self::assertSame(['HIGHER_CONSISTENCY'], array_column(self::openFgaChecks(), 'consistency'));
    }

    public function testAnAdminOfTheOrganizationWithoutAMembershipEntersTheTenant(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: Uuid::v4());
        $organization = new Ulid();
        AuthorizationTuples::tenantOf(self::getContainer(), $tenant, $organization);
        AuthorizationTuples::organizationAdmin(self::getContainer(), $organization, $this->principal);

        self::assertSame(['tenantId' => (string) $tenant], self::call($this->client, 'GET', self::probe($tenant), $this->token));
        self::assertSame([sprintf('tenant:%s#can_view_tenant@user:%s', $tenant, $this->principal->toRfc4122())], array_column(self::openFgaChecks(), 'check'));
    }

    public function testATenantLessRouteAsksNoMembership(): void
    {
        self::call($this->client, 'GET', '/v1/tenancy-probe', $this->token);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], self::openFgaChecks());
    }

    private static function probe(Ulid $tenant): string
    {
        return '/v1/tenants/' . $tenant . '/tenancy-probe';
    }

    /**
     * @return array<string, string>
     */
    private static function headers(string $token): array
    {
        return ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    }

    private static function model(): string
    {
        return dirname(__DIR__, 5) . '/contracts/authz/model.json';
    }

    /**
     * Removes the membership of the principal as another owner: the row, then the tuple through the TupleStore, then the
     * commit.
     */
    private function removeMembership(Ulid $tenant, Uuid $principal, Uuid $remover): void
    {
        $container = self::getContainer();
        $context = $container->get(TenantContext::class);
        $transaction = $container->get(TenantTransaction::class);
        $commands = $container->get(CommandBus::class);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        self::assertInstanceOf(CommandBus::class, $commands);

        $context->reset();
        $context->enter($tenant);
        try {
            $transaction->run(static fn() => $commands->dispatch(new RemoveMemberCommand(Principal::user($remover), $tenant, $principal)));
        } finally {
            $context->reset();
        }
    }

    /**
     * Deletes the owner tuple of the principal with the client alone, which opens no window of higher consistency.
     */
    private function deleteOwnerTuple(Ulid $tenant): void
    {
        $client = self::getContainer()->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $client);
        $client->write(deletes: [new TupleKey((string) Principal::user($this->principal), 'owner', 'tenant:' . $tenant)]);
    }
}
