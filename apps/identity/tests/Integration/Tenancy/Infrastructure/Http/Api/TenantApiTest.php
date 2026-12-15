<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\Command\CreateTenantCommandHandler;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\CreateTenantProcessor;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\FailAfterTenantInsert;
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
        $organization = self::call($this->client, 'POST', '/v1/organizations', $this->token, ['name' => 'Riverside Allotments']);
        self::assertIsString($organization['id'] ?? null);
        $this->organizationId = $organization['id'];
    }

    public function testCreatesAnActiveTenantOfTheOrganization(): void
    {
        $tenant = self::call($this->client, 'POST', $this->tenants(), $this->token, ['name' => ' North plots ']);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['id', 'organizationId', 'name'], array_keys($tenant));
        self::assertSame([$this->organizationId, 'North plots'], [$tenant['organizationId'] ?? null, $tenant['name'] ?? null]);
        self::assertIsString($tenant['id'] ?? null);
        self::assertSame(
            [['tenant_id' => Ulid::fromString($tenant['id'])->toRfc4122(), 'name' => 'North plots', 'status' => 'active']],
            TenancyRows::tenantsOf(Ulid::fromString($this->organizationId)->toRfc4122()),
        );
        self::assertSame(['tenantId' => $tenant['id']], self::call($this->client, 'GET', sprintf('/v1/tenants/%s/tenancy-probe', $tenant['id']), $this->token));
    }

    protected function tearDown(): void
    {
        FailAfterTenantInsert::$armed = false;
        self::selfSignUp(true);
        parent::tearDown();
    }

    public function testTheCreatorIsTheOnlyMemberAndOwnsTheTenant(): void
    {
        $memberships = TenancyRows::memberships();

        $tenant = self::call($this->client, 'POST', $this->tenants(), $this->token, ['name' => 'North plots']);

        self::assertResponseStatusCodeSame(201);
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

        $problem = self::call($this->client, 'POST', $this->tenants(), $stranger, ['name' => 'North plots']);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('user-not-found', $problem['type'] ?? null);
        self::assertSame([$tenants, $memberships], [TenancyRows::tenants(), TenancyRows::memberships()]);
    }

    public function testThePrincipalNeedsThePermissionToCreateATenantOfTheOrganization(): void
    {
        self::call($this->client, 'POST', $this->tenants(), $this->token, ['name' => 'North plots']);

        $checked = [];
        foreach (CapturedLog::records() as $record) {
            $context = $record['context'] ?? null;
            if (is_array($context) && 'can_create_tenant' === ($context['permission'] ?? null)) {
                $checked[] = $context['object'] ?? null;
            }
        }

        self::assertSame(['organization:' . $this->organizationId], $checked);
    }

    public function testAnUnknownOrganizationIsANotFoundProblemAndNothingIsCreated(): void
    {
        $tenants = TenancyRows::tenants();

        $problem = self::call($this->client, 'POST', sprintf('/v1/organizations/%s/tenants', new Ulid()), $this->token, ['name' => 'North plots']);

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
