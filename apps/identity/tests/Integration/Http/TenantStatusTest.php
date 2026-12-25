<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Infrastructure\Tenancy\StoredTenantStatuses;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use GardenManager\Platform\Tenancy\Http\TenantStatusGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The status gate of the API, in front of the tenancy and transaction probes of the test environment, for a member of
 * each tenant.
 */
#[CoversClass(TenantStatusGate::class)]
#[CoversClass(StoredTenantStatuses::class)]
final class TenantStatusTest extends WebTestCase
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

    public function testAnActiveTenantTakesTheRequest(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($this->token));

        self::assertSame(['tenantId' => (string) $tenant], self::call($this->client, 'GET', '/v1/tenants/' . $tenant . '/tenancy-probe', $this->token));
    }

    /**
     * @return iterable<string, array{TenantStatus, int, string, string, string}>
     */
    public static function refusedStatuses(): iterable
    {
        yield 'provisioning' => [TenantStatus::Provisioning, 409, 'tenant-provisioning', 'Tenant provisioning', 'Tenant %s is still being provisioned.'];
        yield 'failed, for a member by a cached check' => [TenantStatus::Failed, 409, 'tenant-provisioning-failed', 'Tenant provisioning failed', 'The provisioning of tenant %s failed.'];
        yield 'suspended' => [TenantStatus::Suspended, 403, 'tenant-suspended', 'Tenant suspended', 'Tenant %s is suspended.'];
        yield 'deleting' => [TenantStatus::Deleting, 410, 'tenant-deleting', 'Tenant being deleted', 'Tenant %s is being deleted.'];
    }

    #[DataProvider('refusedStatuses')]
    public function testATenantThatIsNotActiveIsAProblemOfItsStatus(TenantStatus $status, int $code, string $type, string $title, string $detail): void
    {
        $tenant = StoredTenants::create(self::getContainer(), $status, AuthorizationTuples::principalOf($this->token));

        $problem = self::call($this->client, 'GET', '/v1/tenants/' . $tenant . '/tenancy-probe', $this->token);

        self::assertResponseStatusCodeSame($code);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(['type' => $type, 'title' => $title, 'status' => $code, 'detail' => sprintf($detail, $tenant)], $problem);
        self::assertSame([], $this->probeLines(), 'The probe never ran.');
    }

    public function testATenantWithoutItsRowIsNotFoundForAMemberOfIt(): void
    {
        $tenant = new Ulid();
        AuthorizationTuples::member(self::getContainer(), $tenant, AuthorizationTuples::principalOf($this->token));

        $problem = self::call($this->client, 'GET', '/v1/tenants/' . $tenant . '/tenancy-probe', $this->token);

        self::assertResponseStatusCodeSame(404);
        self::assertSame(['type' => 'tenant-not-found', 'title' => 'Tenant not found', 'status' => 404, 'detail' => sprintf('There is no tenant %s.', $tenant)], $problem);
    }

    public function testASuspendedTenantTakesNoWrite(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), TenantStatus::Suspended, AuthorizationTuples::principalOf($this->token));
        $principal = Uuid::v4()->toRfc4122();

        self::call($this->client, 'POST', '/v1/tenants/' . $tenant . '/transaction-probe/write?principal=' . $principal, $this->token);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->recordsOf($principal));
        $refusals = array_values(array_filter(
            CapturedLog::records(),
            static fn(array $record): bool => is_array($record['context'] ?? null) && 'tenant-suspended' === ($record['context']['problem_type'] ?? null),
        ));
        self::assertCount(1, $refusals);
        self::assertSame(['warning', (string) $tenant], [$refusals[0]['level'] ?? null, $refusals[0]['tenant_id'] ?? null]);
    }

    public function testATenantLessRouteIsNeverGated(): void
    {
        self::assertNull(self::call($this->client, 'GET', '/v1/tenancy-probe', $this->token)['tenantId'] ?? null);
        self::assertResponseStatusCodeSame(200);
    }

    private function recordsOf(string $principal): mixed
    {
        $transaction = self::getContainer()->get(TenantTransaction::class);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        self::assertInstanceOf(Connection::class, $connection);

        return $transaction->run(static fn(): mixed => $connection->fetchOne('SELECT count(*) FROM app_user WHERE principal_id = ?', [$principal]));
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function probeLines(): array
    {
        return array_values(array_filter(CapturedLog::records(), static fn(array $record): bool => 'The tenancy probe read its tenant.' === ($record['message'] ?? null)));
    }
}
