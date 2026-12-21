<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use GardenManager\Platform\Tenancy\Exception\TenantNotAvailable;
use GardenManager\Platform\Tenancy\Http\TenantResolver;
use GardenManager\Platform\Tenancy\Log\ContextTenantId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The TenantContext of the API, through the tenancy probe of the test environment.
 */
#[CoversClass(TenantResolver::class)]
#[CoversClass(ContextTenantId::class)]
final class TenantContextTest extends WebTestCase
{
    use ApiRequests;

    private const string ALICE = '0b1f6c2e-5d4a-4e3b-8c7d-9a1e2f3b4c5d';

    private KernelBrowser $client;
    private string $token;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->token = StubOidcProvider::accessToken(self::ALICE);
        CapturedLog::clear();
    }

    public function testATenantScopedRouteExposesTheTenantOfTheUrl(): void
    {
        $tenant = (string) StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($this->token));

        self::assertSame(['tenantId' => $tenant], self::call($this->client, 'GET', '/v1/tenants/' . $tenant . '/tenancy-probe', $this->token));
        self::assertSame([$tenant], $this->loggedTenantsOfTheProbe());
    }

    #[TestWith(['garden'])]
    #[TestWith(['01jg2zd8a9b7c6d5e4f3g2h1j0'])]
    #[TestWith(['0193f6b8-a1b2-7c3d-8e4f-5a6b7c8d9e0f'])]
    public function testAMalformedTenantIsANotFoundProblem(string $tenant): void
    {
        $problem = self::call($this->client, 'GET', '/v1/tenants/' . $tenant . '/tenancy-probe', $this->token);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(['type' => 'not-found', 'title' => 'Not Found', 'status' => 404], array_intersect_key($problem, ['type' => true, 'title' => true, 'status' => true]));
    }

    public function testARequestWithoutAnAccessTokenLearnsNothingAboutTheTenant(): void
    {
        self::call($this->client, 'GET', '/v1/tenants/garden/tenancy-probe');

        self::assertResponseStatusCodeSame(401);
    }

    public function testReadingTheTenantOnATenantLessRouteThrowsTheDedicatedException(): void
    {
        self::assertSame([
            'tenantId' => null,
            'exception' => TenantNotAvailable::class,
            'message' => 'The route "test_tenancy_probe_tenant_less" is tenant-less, so there is no tenant to read (The tenancy probe of a tenant-less route.).',
        ], self::call($this->client, 'GET', '/v1/tenancy-probe', $this->token));
    }

    public function testTheSecondRequestOfAWorkerNeverSeesTheTenantOfTheFirst(): void
    {
        $this->client->disableReboot();
        $first = (string) StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($this->token));
        $second = (string) StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($this->token));

        self::assertSame(['tenantId' => $first], self::call($this->client, 'GET', '/v1/tenants/' . $first . '/tenancy-probe', $this->token));
        self::assertSame(['tenantId' => $second], self::call($this->client, 'GET', '/v1/tenants/' . $second . '/tenancy-probe', $this->token));
        self::assertSame(TenantNotAvailable::class, self::call($this->client, 'GET', '/v1/tenancy-probe', $this->token)['exception'] ?? null);
        self::assertSame([$first, $second], $this->loggedTenantsOfTheProbe());
    }

    public function testTheLinesOfATenantLessRouteNameNoTenant(): void
    {
        $this->client->disableReboot();
        self::call($this->client, 'GET', '/v1/tenants/' . StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($this->token)) . '/tenancy-probe', $this->token);
        CapturedLog::clear();

        self::call($this->client, 'POST', '/v1/me/session', $this->token);

        self::assertResponseIsSuccessful();
        self::assertNotSame([], CapturedLog::records());
        self::assertSame([], array_filter(array_column(CapturedLog::records(), 'tenant_id'), static fn(mixed $tenant): bool => null !== $tenant));
    }

    /**
     * @return list<mixed>
     */
    private function loggedTenantsOfTheProbe(): array
    {
        $records = array_filter(CapturedLog::records(), static fn(array $record): bool => 'The tenancy probe read its tenant.' === ($record['message'] ?? null));

        return array_column($records, 'tenant_id');
    }
}
