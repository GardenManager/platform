<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\Command\CreateTenantCommandHandler;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\CreateTenantProcessor;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\FailAfterTenantInsert;
use GardenManager\Identity\Tests\Fixture\Tenancy\Provisioning;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * POST /v1/organizations/{organizationId}/tenants, with access tokens of the stub provider.
 */
#[CoversClass(CreateTenantProcessor::class)]
#[CoversClass(CreateTenantCommandHandler::class)]
final class TenantApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;
    use SelfSignUp;

    private KernelBrowser $client;
    private string $subject;
    private string $token;
    private string $organizationId;

    protected function setUp(): void
    {
        CapturedLog::clear();
        $this->client = self::createClient();
        $this->subject = Uuid::v4()->toRfc4122();
        $this->token = StubOidcProvider::accessToken($this->subject, ['email' => 'jo@example.com', 'email_verified' => true]);
        self::startSession($this->client, $this->token);
        $organization = self::createOrganization($this->client, $this->token);
        self::assertIsString($organization['id'] ?? null);
        $this->organizationId = $organization['id'];
    }

    public function testCreatesAPendingTenantOfTheOrganizationThatTakesNoRequestBeforeItIsProvisioned(): void
    {
        $tenant = self::call($this->client, 'POST', $this->tenants(), $this->token, ['name' => ' North plots ']);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertIsString($tenant['id'] ?? null);
        self::assertSame(['id' => $tenant['id'], 'organizationId' => $this->organizationId, 'name' => 'North plots', 'status' => 'provisioning'], $tenant);
        $tenantId = Ulid::fromString($tenant['id'])->toRfc4122();
        self::assertSame(
            [['tenant_id' => $tenantId, 'name' => 'North plots', 'status' => 'provisioning']],
            TenancyRows::tenantsOf(Ulid::fromString($this->organizationId)->toRfc4122()),
        );
        self::assertSame([1, []], [TenancyRows::startsOf($tenantId), TenancyRows::membershipsOf($tenantId)]);
        $probe = sprintf('/v1/tenants/%s/tenancy-probe', $tenant['id']);
        self::assertSame('tenant-provisioning', self::call($this->client, 'GET', $probe, $this->token)['type'] ?? null, 'Its founder administers the organization and learns why nobody is let in yet.');

        Provisioning::complete(self::getContainer(), Ulid::fromString($tenant['id']));

        self::assertSame(['tenantId' => $tenant['id']], self::call($this->client, 'GET', $probe, $this->token));
    }

    protected function tearDown(): void
    {
        FailAfterTenantInsert::$armed = false;
        self::selfSignUp(true);
        parent::tearDown();
    }

    public function testTheFounderIsTheOnlyMemberAndOwnsTheTenant(): void
    {
        $memberships = TenancyRows::memberships();

        $tenant = self::createTenant($this->client, $this->token, $this->organizationId);

        self::assertIsString($tenant['id'] ?? null);
        self::assertSame(
            [['user_id' => self::principalIdOf($this->subject)->toRfc4122(), 'role' => 'owner']],
            TenancyRows::membershipsOf(Ulid::fromString($tenant['id'])->toRfc4122()),
        );
        self::assertSame($memberships + 1, TenancyRows::memberships());
    }

    public function testAFailureAfterTheTenantIsWrittenLeavesNeitherTheTenantNorItsMembership(): void
    {
        $memberships = TenancyRows::memberships();
        FailAfterTenantInsert::$armed = true;

        $problem = self::call($this->client, 'POST', $this->tenants(), $this->token, ['name' => 'North plots']);

        self::assertResponseStatusCodeSame(500);
        self::assertSame('internal-server-error', $problem['type'] ?? null);
        self::assertSame([], TenancyRows::tenantsOf(Ulid::fromString($this->organizationId)->toRfc4122()));
        self::assertSame($memberships, TenancyRows::memberships());
    }

    public function testWithoutAUserRecordItIsANotFoundProblemAndNothingIsCreated(): void
    {
        $tenants = TenancyRows::tenants();
        $memberships = TenancyRows::memberships();
        $stranger = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email' => 'kai@example.com', 'email_verified' => true]);
        AuthorizationTuples::organizationAdmin(self::getContainer(), Ulid::fromString($this->organizationId), AuthorizationTuples::principalOf($stranger));

        $problem = self::call($this->client, 'POST', $this->tenants(), $stranger, ['name' => 'North plots']);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('user-not-found', $problem['type'] ?? null);
        self::assertSame([$tenants, $memberships], [TenancyRows::tenants(), TenancyRows::memberships()]);
    }

    public function testAnAdminOfTheOrganizationCreatesATenantAfterACheckThatReadsTheDatastore(): void
    {
        self::call($this->client, 'POST', $this->tenants(), $this->token, ['name' => 'North plots']);

        self::assertResponseStatusCodeSame(201);
        self::assertContains(
            ['check' => sprintf('organization:%s#can_create_tenant@user:%s', $this->organizationId, self::principalIdOf($this->subject)->toRfc4122()), 'consistency' => 'HIGHER_CONSISTENCY'],
            self::openFgaChecks(),
        );
    }

    public function testAUserWhoIsNoAdminOfTheOrganizationGetsAPermissionProblemAndNothingIsCreated(): void
    {
        $tenants = TenancyRows::tenants();
        $member = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email' => 'kai@example.com', 'email_verified' => true]);
        self::startSession($this->client, $member);

        $problem = self::call($this->client, 'POST', $this->tenants(), $member, ['name' => 'North plots']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('permission-denied', $problem['type'] ?? null);
        self::assertSame($tenants, TenancyRows::tenants());
    }

    public function testAnUnknownOrganizationIsAPermissionProblem(): void
    {
        $problem = self::call($this->client, 'POST', sprintf('/v1/organizations/%s/tenants', new Ulid()), $this->token, ['name' => 'North plots']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('permission-denied', $problem['type'] ?? null);
    }

    public function testAnUnknownOrganizationThatThePrincipalAdministersIsANotFoundProblemAndNothingIsCreated(): void
    {
        $tenants = TenancyRows::tenants();
        $unknown = new Ulid();
        AuthorizationTuples::organizationAdmin(self::getContainer(), $unknown, self::principalIdOf($this->subject));

        $problem = self::call($this->client, 'POST', sprintf('/v1/organizations/%s/tenants', $unknown), $this->token, ['name' => 'North plots']);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('organization-not-found', $problem['type'] ?? null);
        self::assertSame($tenants, TenancyRows::tenants());
    }

    public function testAnOrganizationIdThatIsNoUlidIsNotFound(): void
    {
        self::assertSame('not-found', self::call($this->client, 'POST', '/v1/organizations/riverside/tenants', $this->token, ['name' => 'North plots'])['type'] ?? null);
        self::assertResponseStatusCodeSame(404);
    }

    public function testABlankNameIsAValidationProblem(): void
    {
        $problem = self::call($this->client, 'POST', $this->tenants(), $this->token, ['name' => '']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['name'], array_column(is_array($problem['violations'] ?? null) ? $problem['violations'] : [], 'propertyPath'));
    }

    public function testTheSameIdempotencyKeyReturnsTheOriginalTenant(): void
    {
        $headers = [IdempotencyKeys::HEADER => '3f2c1d0e-9b8a-4f7e-a6d5-c4b3a2918070'];

        $first = self::call($this->client, 'POST', $this->tenants(), $this->token, ['name' => 'North plots'], $headers);
        $repeated = self::call($this->client, 'POST', $this->tenants(), $this->token, ['name' => 'North plots'], $headers);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame(IdempotencyKeys::REPLAYED_HEADER, 'true');
        self::assertSame($first, $repeated);
        self::assertCount(1, TenancyRows::tenantsOf(Ulid::fromString($this->organizationId)->toRfc4122()));
    }

    private function tenants(): string
    {
        return sprintf('/v1/organizations/%s/tenants', $this->organizationId);
    }
}
