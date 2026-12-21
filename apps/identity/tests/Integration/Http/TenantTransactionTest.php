<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Persistence\Http\RequestTransaction;
use GardenManager\Platform\Persistence\TenantIdSetting;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The tenant transaction of the API's requests, through the transaction probe of the test environment, on one kernel
 * as a worker of FrankenPHP keeps it.
 */
#[CoversClass(RequestTransaction::class)]
#[CoversClass(TenantIdSetting::class)]
final class TenantTransactionTest extends WebTestCase
{
    use ApiRequests;

    private const string ALICE = '0b1f6c2e-5d4a-4e3b-8c7d-9a1e2f3b4c5d';

    private KernelBrowser $client;
    private string $token;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->token = StubOidcProvider::accessToken(self::ALICE);
    }

    public function testTheSettingIsTheTenantOfTheUrlInsideTheTransactionAndEmptyAfterItsCommit(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($this->token));

        $probe = self::call($this->client, 'GET', '/v1/tenants/' . $tenant . '/transaction-probe', $this->token);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['open' => true, 'tenant' => $tenant->toRfc4122(), 'read_only' => 'on'], array_intersect_key($probe, ['open' => true, 'tenant' => true, 'read_only' => true]));
        self::assertSame($probe['backend'] ?? null, $this->native("SELECT pg_backend_pid()"));
        self::assertSame('', $this->native("SELECT current_setting('app.tenant_id', true)"));
    }

    public function testAPostRequestIsReadWrite(): void
    {
        self::assertSame('off', self::call($this->client, 'POST', '/v1/tenants/' . StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($this->token)) . '/transaction-probe', $this->token)['read_only'] ?? null);
    }

    public function testATenantLessRouteRunsInATransactionWithoutTheTenantOfTheRequestBefore(): void
    {
        self::call($this->client, 'GET', '/v1/tenants/' . StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($this->token)) . '/transaction-probe', $this->token);

        $probe = self::call($this->client, 'POST', '/v1/transaction-probe', $this->token);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['open' => true, 'tenant' => '', 'read_only' => 'off'], array_intersect_key($probe, ['open' => true, 'tenant' => true, 'read_only' => true]));
    }

    public function testAWriteInAGetRequestFailsWithTheReadOnlyErrorOfPostgresql(): void
    {
        $principal = Uuid::v4()->toRfc4122();

        $problem = self::call($this->client, 'GET', '/v1/tenants/' . StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($this->token)) . '/transaction-probe/write?principal=' . $principal, $this->token);

        self::assertResponseStatusCodeSame(500);
        self::assertIsString($problem['detail'] ?? null);
        self::assertStringContainsString('SQLSTATE[25006]: Read only sql transaction: 7 ERROR:  cannot execute INSERT in a read-only transaction', $problem['detail']);
        self::assertSame(0, $this->records($principal));
    }

    public function testARequestThatThrowsLeavesNoTransactionOnTheWorker(): void
    {
        $principal = Uuid::v4()->toRfc4122();

        self::call($this->client, 'POST', '/v1/tenants/' . StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($this->token)) . '/transaction-probe/failure?principal=' . $principal, $this->token);

        self::assertResponseStatusCodeSame(500);
        self::assertFalse($this->connection()->isTransactionActive());
        self::assertFalse($this->nativeConnection()->inTransaction());
        self::assertSame(0, $this->records($principal));
        $tenant = StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($this->token));
        self::assertSame($tenant->toRfc4122(), self::call($this->client, 'POST', '/v1/tenants/' . $tenant . '/transaction-probe', $this->token)['tenant'] ?? null);
    }

    public function testAPostRequestCommitsItsWrite(): void
    {
        $principal = Uuid::v4()->toRfc4122();

        self::call($this->client, 'POST', '/v1/tenants/' . StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($this->token)) . '/transaction-probe/write?principal=' . $principal, $this->token);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $this->records($principal));
    }

    private function records(string $principal): mixed
    {
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        $connection = $this->connection();

        return $transaction->run(static fn(): mixed => $connection->fetchOne('SELECT count(*) FROM app_user WHERE principal_id = ?', [$principal]));
    }

    /**
     * The value of $sql on the session of the tenant connection, below its guard.
     */
    private function native(string $sql): mixed
    {
        $statement = $this->nativeConnection()->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    private function nativeConnection(): PDO
    {
        $native = $this->connection()->getNativeConnection();
        self::assertInstanceOf(PDO::class, $native);

        return $native;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
