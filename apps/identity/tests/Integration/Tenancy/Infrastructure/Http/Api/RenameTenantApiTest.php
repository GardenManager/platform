<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Command\RenameTenantCommandHandler;
use GardenManager\Identity\Tenancy\Application\Query\GetTenantQueryHandler;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\RenameTenantProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\TenantDetailsProvider;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * GET and PATCH /v1/tenants/{tenantId}, inside the tenant of the URL, with access tokens of the stub provider.
 */
#[CoversClass(RenameTenantProcessor::class)]
#[CoversClass(RenameTenantCommandHandler::class)]
#[CoversClass(GetTenantQueryHandler::class)]
#[CoversClass(TenantDetailsProvider::class)]
final class RenameTenantApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;
    use SelfSignUp;

    private const string CREATED = '"1"';

    private KernelBrowser $client;
    private string $token;
    private string $organizationId;
    private string $tenantId;

    protected function setUp(): void
    {
        CapturedLog::clear();
        $this->client = self::createClient();
        $this->token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email' => 'jo@example.com', 'email_verified' => true]);
        self::startSession($this->client, $this->token);
        $organization = self::createOrganization($this->client, $this->token);
        self::assertIsString($organization['id'] ?? null);
        $this->organizationId = $organization['id'];
        $tenant = self::createTenant($this->client, $this->token, $this->organizationId);
        self::assertIsString($tenant['id'] ?? null);
        $this->tenantId = $tenant['id'];
    }

    public function testRenamesTheTenantOfTheUrlAndAnswersIt(): void
    {
        $tenant = $this->rename($this->tenantId, ['name' => ' South plots ']);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(
            ['id' => $this->tenantId, 'organizationId' => $this->organizationId, 'name' => 'South plots', 'status' => 'active'],
            $tenant,
        );
        self::assertSame(
            [['tenant_id' => Ulid::fromString($this->tenantId)->toRfc4122(), 'name' => 'South plots', 'status' => 'active']],
            TenancyRows::tenantsOf(Ulid::fromString($this->organizationId)->toRfc4122()),
        );
        $mine = self::call($this->client, 'GET', '/v1/me/tenants', $this->token);
        self::assertSame([['id' => $this->tenantId, 'name' => 'South plots', 'status' => 'active', 'access' => 'member']], $mine['items'] ?? null);
    }

    public function testANameThatIsBlankOrTooLongIsAValidationProblemAndNothingChanges(): void
    {
        foreach (['   ', str_repeat('a', 256)] as $name) {
            $problem = $this->rename($this->tenantId, ['name' => $name]);

            self::assertResponseStatusCodeSame(422);
            self::assertSame('validation-failed', $problem['type'] ?? null);
            $violations = $problem['violations'] ?? null;
            self::assertIsArray($violations);
            self::assertSame(['name'], array_column($violations, 'propertyPath'));
        }
        $problem = $this->rename($this->tenantId, []);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation-failed', $problem['type'] ?? null);
        self::assertSame('North plots', TenancyRows::tenantsOf(Ulid::fromString($this->organizationId)->toRfc4122())[0]['name'] ?? null);
    }

    public function testThePrincipalNeedsTheMembershipAndThePermissionToManageTheTenantAndToViewItsAnswer(): void
    {
        $this->rename($this->tenantId, ['name' => 'South plots']);

        $principal = AuthorizationTuples::principalOf($this->token)->toRfc4122();
        self::assertSame([
            ['check' => sprintf('tenant:%s#can_view_tenant@user:%s', $this->tenantId, $principal), 'consistency' => 'HIGHER_CONSISTENCY'],
            ['check' => sprintf('tenant:%s#can_manage_tenant@user:%s', $this->tenantId, $principal), 'consistency' => 'HIGHER_CONSISTENCY'],
        ], self::openFgaChecks(), 'Within 10 s of the authorization writes that created its tenant every check of the creator reads the datastore, and the answer of the gate serves the view.');
    }

    public function testAPlainMemberGetsAPermissionProblemAndTheNameStays(): void
    {
        $member = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        AuthorizationTuples::member(self::getContainer(), Ulid::fromString($this->tenantId), AuthorizationTuples::principalOf($member));
        $this->token = $member;

        $problem = $this->rename($this->tenantId, ['name' => 'South plots']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('permission-denied', $problem['type'] ?? null);
        self::assertSame('North plots', TenancyRows::tenantsOf(Ulid::fromString($this->organizationId)->toRfc4122())[0]['name'] ?? null);
    }

    public function testOnlyTheTenantOfTheUrlIsRenamed(): void
    {
        $other = self::call($this->client, 'POST', sprintf('/v1/organizations/%s/tenants', $this->organizationId), $this->token, ['name' => 'East plots']);
        self::assertIsString($other['id'] ?? null);

        $this->rename($this->tenantId, ['name' => 'South plots']);

        self::assertResponseStatusCodeSame(200);
        $names = array_column(TenancyRows::tenantsOf(Ulid::fromString($this->organizationId)->toRfc4122()), 'name', 'tenant_id');
        self::assertSame('South plots', $names[Ulid::fromString($this->tenantId)->toRfc4122()] ?? null);
        self::assertSame('East plots', $names[Ulid::fromString($other['id'])->toRfc4122()] ?? null);
    }

    public function testAnUnknownTenantIsRefusedByTheMembershipGate(): void
    {
        $problem = $this->rename((string) new Ulid(), ['name' => 'South plots']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('tenant-access-revoked', $problem['type'] ?? null);
    }

    public function testASuspendedTenantIsRefusedByTheStatusGateAndKeepsItsName(): void
    {
        $tenantId = StoredTenants::create(self::getContainer(), TenantStatus::Suspended, AuthorizationTuples::principalOf($this->token));

        $problem = $this->rename((string) $tenantId, ['name' => 'South plots']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('tenant-suspended', $problem['type'] ?? null);
    }

    public function testAMemberReadsTheTenantWithTheVersionThatAChangeNames(): void
    {
        $tenant = self::call($this->client, 'GET', '/v1/tenants/' . $this->tenantId, $this->token);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $this->tenantId, 'organizationId' => $this->organizationId, 'name' => 'North plots', 'status' => 'active'], $tenant);
        self::assertResponseHeaderSame('ETag', self::CREATED);
        $this->rename($this->tenantId, ['name' => 'South plots']);
        self::assertResponseHeaderSame('ETag', '"2"');
        self::call($this->client, 'GET', '/v1/tenants/' . $this->tenantId, $this->token);
        self::assertResponseHeaderSame('ETag', '"2"');
    }

    public function testAChangeOfTheStatusLeavesTheVersionThatARenameNames(): void
    {
        $tenant = Tenant::provision(Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', new DateTimeImmutable()), 'North plots', new DateTimeImmutable());
        $tenant->activate(new DateTimeImmutable());
        $tenant->suspend(new DateTimeImmutable());
        $tenant->activate(new DateTimeImmutable());
        self::assertSame(1, $tenant->version());
    }

    public function testARenameWithoutAVersionOrWithAnEarlierOneIsAProblemAndTheNameStays(): void
    {
        $this->rename($this->tenantId, ['name' => 'South plots']);
        foreach ([[null, 428, 'if-match-missing'], ['*', 428, 'if-match-missing'], [self::CREATED, 412, 'version-stale']] as [$etag, $status, $type]) {
            $problem = $this->rename($this->tenantId, ['name' => 'Lost plots'], $etag);

            self::assertResponseStatusCodeSame($status);
            self::assertSame($type, $problem['type'] ?? null);
        }
        self::assertSame('South plots', TenancyRows::tenantsOf(Ulid::fromString($this->organizationId)->toRfc4122())[0]['name'] ?? null);
    }

    public function testAPlainJsonBodyIsAnUnsupportedMediaType(): void
    {
        self::call($this->client, 'PATCH', '/v1/tenants/' . $this->tenantId, $this->token, ['name' => 'South plots'], ['If-Match' => self::CREATED]);

        self::assertResponseStatusCodeSame(415);
    }

    /**
     * @param array<string, mixed> $patch
     *
     * @return array<array-key, mixed>
     */
    private function rename(string $tenantId, array $patch, ?string $etag = self::CREATED): array
    {
        return self::patch($this->client, '/v1/tenants/' . $tenantId, $this->token, $patch, $etag);
    }
}
