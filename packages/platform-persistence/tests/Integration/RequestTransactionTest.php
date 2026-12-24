<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use GardenManager\Platform\Persistence\Dbal\TenantTransactionConnection;
use GardenManager\Platform\Persistence\Exception\AbortedTransaction;
use GardenManager\Platform\Persistence\Exception\StatementOutsideTransaction;
use GardenManager\Platform\Persistence\Http\RequestTransaction;
use GardenManager\Platform\Persistence\PrincipalIdSetting;
use GardenManager\Platform\Persistence\TenantIdSetting;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Persistence\Tests\Fixture\Database;
use GardenManager\Platform\Persistence\Tests\Fixture\Entity\Probe;
use GardenManager\Platform\Persistence\Tests\Fixture\ExceptionRecorder;
use GardenManager\Platform\Persistence\Tests\Fixture\HeaderPrincipalId;
use GardenManager\Platform\Persistence\Tests\Fixture\RecordingLogger;
use GardenManager\Platform\Persistence\Tests\Fixture\TestKernel;
use GardenManager\Platform\Persistence\Tests\Fixture\TransactionStatuses;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * The requests of one kernel against platform_test, as a worker of FrankenPHP handles them one after the other.
 */
#[CoversClass(RequestTransaction::class)]
#[CoversClass(TenantTransaction::class)]
#[CoversClass(TenantTransactionConnection::class)]
#[CoversClass(TenantIdSetting::class)]
#[CoversClass(PrincipalIdSetting::class)]
final class RequestTransactionTest extends TestCase
{
    private Connection $owner;
    private TestKernel $kernel;

    protected function setUp(): void
    {
        $this->owner = Database::owner();
        $this->kernel = new TestKernel();
        $this->kernel->boot();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        $this->owner->close();
    }

    public function testTheSettingIsTheTenantInsideTheTransactionAndEmptyAfterItsCommitOnTheSameConnection(): void
    {
        $tenant = new Ulid();

        $settings = $this->settings('GET', '/v1/tenants/' . $tenant . '/settings');

        self::assertSame($tenant->toRfc4122(), $settings['tenant']);
        self::assertSame($settings['backend'], Database::nativeValue($this->connection(), 'SELECT pg_backend_pid()'));
        self::assertSame('', Database::nativeValue($this->connection(), "SELECT current_setting('app.tenant_id', true)"));
        self::assertFalse(Database::native($this->connection())->inTransaction());
    }

    public function testThePrincipalIsSetInTheSameTransactionInsideAndOutsideATenant(): void
    {
        $principal = Uuid::v4()->toRfc4122();
        $tenant = new Ulid();

        $inside = $this->settings('GET', '/v1/tenants/' . $tenant . '/settings', $principal);
        $outside = $this->settings('POST', '/v1/settings', $principal);

        self::assertSame([$tenant->toRfc4122(), $principal], [$inside['tenant'], $inside['principal']]);
        self::assertSame(['', $principal], [$outside['tenant'], $outside['principal']]);
        self::assertSame('', Database::nativeValue($this->connection(), "SELECT current_setting('app.principal_id', true)"));
    }

    public function testARequestWithoutAPrincipalHasAnEmptyPrincipalAfterOneWithAPrincipal(): void
    {
        $this->settings('GET', '/v1/settings', Uuid::v4()->toRfc4122());

        self::assertSame('', $this->settings('GET', '/v1/settings')['principal']);
    }

    public function testTheStatusGateOfTheTenancyAsksInsideTheTransaction(): void
    {
        $tenant = new Ulid();

        $this->settings('GET', '/v1/tenants/' . $tenant . '/settings');
        $this->settings('GET', '/v1/settings');

        $statuses = $this->kernel->getContainer()->get(TransactionStatuses::class);
        self::assertInstanceOf(TransactionStatuses::class, $statuses);
        self::assertSame([[(string) $tenant, true]], $statuses->asked);
    }

    public function testATenantLessRouteGetsATransactionWithoutATenant(): void
    {
        $this->settings('POST', '/v1/tenants/' . new Ulid() . '/settings');

        self::assertSame('', $this->settings('GET', '/v1/settings')['tenant']);
    }

    public function testTheNextRequestOfAWorkerHasItsOwnTenant(): void
    {
        $first = new Ulid();
        $second = new Ulid();

        $this->settings('GET', '/v1/tenants/' . $first . '/settings');
        $settings = $this->settings('POST', '/v1/tenants/' . $second . '/settings');

        self::assertSame($second->toRfc4122(), $settings['tenant']);
    }

    public function testAGetRequestIsReadOnlyAndAPostRequestIsNot(): void
    {
        $tenant = '/v1/tenants/' . new Ulid() . '/settings';

        self::assertSame('on', $this->settings('GET', $tenant)['read_only']);
        self::assertSame('off', $this->settings('POST', $tenant)['read_only']);
    }

    public function testASafeRequestOfARouteThatWritesGetsAWritableTransaction(): void
    {
        self::assertSame('off', $this->settings('GET', '/v1/tenants/' . new Ulid() . '/writable-settings')['read_only']);
    }

    public function testAWriteInAGetRequestFailsWithTheReadOnlyErrorOfPostgresql(): void
    {
        $response = $this->handle('GET', '/v1/tenants/' . new Ulid() . '/write?id=read-only');

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $exception = $this->failure();
        self::assertInstanceOf(DriverException::class, $exception);
        self::assertSame('25006', $exception->getSQLState());
        self::assertStringContainsString('cannot execute INSERT in a read-only transaction', $exception->getMessage());
        self::assertSame(0, $this->owner->fetchOne('SELECT count(*) FROM ' . Probe::TABLE));
    }

    public function testAPostRequestCommitsWhatItWrote(): void
    {
        $response = $this->handle('POST', '/v1/tenants/' . new Ulid() . '/write?id=committed');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['written'], $this->owner->fetchFirstColumn('SELECT note FROM ' . Probe::TABLE . " WHERE id = 'committed'"));
    }

    public function testARequestThatThrowsRollsBackAndLeavesNoTransactionOnTheWorker(): void
    {
        $response = $this->handle('POST', '/v1/tenants/' . new Ulid() . '/fail?id=dropped');

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertInstanceOf(RuntimeException::class, $this->failure());
        self::assertFalse($this->connection()->isTransactionActive());
        self::assertFalse(Database::native($this->connection())->inTransaction());
        self::assertSame(0, $this->owner->fetchOne('SELECT count(*) FROM ' . Probe::TABLE));

        $tenant = new Ulid();
        self::assertSame($tenant->toRfc4122(), $this->settings('POST', '/v1/tenants/' . $tenant . '/settings')['tenant']);
    }

    public function testARequestThatLeavesANestedTransactionOpenIsRolledBack(): void
    {
        $response = $this->handle('POST', '/v1/tenants/' . new Ulid() . '/leave-open?id=left-open');

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $exception = $this->failure();
        self::assertInstanceOf(LogicException::class, $exception);
        self::assertSame('The tenant transaction still had 1 nested transaction(s) open, so it was rolled back.', $exception->getMessage());
        self::assertFalse(Database::native($this->connection())->inTransaction());
        self::assertSame(0, $this->owner->fetchOne('SELECT count(*) FROM ' . Probe::TABLE));
    }

    public function testATransactionLeftOpenBetweenTwoRequestsIsRolledBackBeforeTheSecond(): void
    {
        $this->settings('GET', '/v1/tenants/' . new Ulid() . '/settings');
        $this->connection()->beginTransaction();

        $tenant = new Ulid();
        self::assertSame($tenant->toRfc4122(), $this->settings('GET', '/v1/tenants/' . $tenant . '/settings')['tenant']);
        self::assertContains('A transaction was left open on the tenant connection; it was rolled back.', $this->logger()->messages('warning'));
    }

    public function testATransactionBegunAfterTheCommitIsRolledBackWhenTheRequestTerminates(): void
    {
        $response = $this->handle('GET', '/v1/tenants/' . new Ulid() . '/begin-after-response');

        self::assertSame('live', $response->getContent());
        self::assertFalse($this->connection()->isTransactionActive());
        self::assertFalse(Database::native($this->connection())->inTransaction());
        self::assertSame(['A transaction was left open on the tenant connection after the response; it was rolled back.'], $this->logger()->messages('warning'));
    }

    public function testACaughtFailureOutsideASavepointFailsTheRequestInsteadOfLosingItsWritesSilently(): void
    {
        $response = $this->handle('POST', '/v1/tenants/' . new Ulid() . '/swallow?id=swallowed');

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertInstanceOf(AbortedTransaction::class, $this->failure());
        self::assertFalse(Database::native($this->connection())->inTransaction());
        self::assertSame(0, $this->owner->fetchOne('SELECT count(*) FROM ' . Probe::TABLE));
    }

    public function testAFailureCaughtInASavepointKeepsTheRestOfTheRequest(): void
    {
        $response = $this->handle('POST', '/v1/tenants/' . new Ulid() . '/swallow-in-savepoint?id=kept');

        self::assertSame('swallowed in a savepoint', $response->getContent());
        self::assertSame(['written before the failure'], $this->owner->fetchFirstColumn('SELECT note FROM ' . Probe::TABLE));
    }

    public function testACommitThatFailsTurnsTheResponseIntoAnError(): void
    {
        $response = $this->handle('POST', '/v1/tenants/' . new Ulid() . '/fail-at-commit?id=twice');

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertInstanceOf(UniqueConstraintViolationException::class, $this->failure());
        self::assertFalse(Database::native($this->connection())->inTransaction());
        self::assertSame(0, $this->owner->fetchOne('SELECT count(*) FROM ' . Database::DEFERRED_TABLE));
    }

    public function testARouteWithoutATransactionNeverConnects(): void
    {
        $response = $this->handle('GET', '/live');

        self::assertSame('live', $response->getContent());
        self::assertFalse($this->connection()->isConnected());
    }

    public function testAStatementOnARouteWithoutATransactionIsRefused(): void
    {
        $response = $this->handle('GET', '/live/settings');

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertInstanceOf(StatementOutsideTransaction::class, $this->failure());
    }

    public function testTheNextRequestOfAWorkerGetsAnOpenAndEmptyEntityManager(): void
    {
        $tenant = '/v1/tenants/' . new Ulid();
        self::assertSame(Response::HTTP_OK, $this->handle('POST', $tenant . '/persist?id=first')->getStatusCode());
        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $this->handle('POST', $tenant . '/persist?id=first')->getStatusCode());

        self::assertSame(['open' => true, 'managed' => 0], $this->json('GET', $tenant . '/entity-manager'));
    }

    /**
     * @return array{tenant: mixed, principal: mixed, read_only: mixed, backend: mixed}
     */
    private function settings(string $method, string $uri, ?string $principal = null): array
    {
        $settings = $this->json($method, $uri, $principal);
        self::assertArrayHasKey('tenant', $settings);
        self::assertArrayHasKey('principal', $settings);
        self::assertArrayHasKey('read_only', $settings);
        self::assertArrayHasKey('backend', $settings);

        return ['tenant' => $settings['tenant'], 'principal' => $settings['principal'], 'read_only' => $settings['read_only'], 'backend' => $settings['backend']];
    }

    /**
     * @return array<string, mixed>
     */
    private function json(string $method, string $uri, ?string $principal = null): array
    {
        $response = $this->handle($method, $uri, $principal);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $this->failure()?->getMessage());
        $content = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($content);

        /** @var array<string, mixed> $content */
        return $content;
    }

    private function handle(string $method, string $uri, ?string $principal = null): Response
    {
        $this->recorder()->exception = null;
        $request = Request::create($uri, $method);
        if (null !== $principal) {
            $request->headers->set(HeaderPrincipalId::HEADER, $principal);
        }
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }

    private function failure(): ?Throwable
    {
        return $this->recorder()->exception;
    }

    private function connection(): Connection
    {
        $connection = $this->kernel->getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private function recorder(): ExceptionRecorder
    {
        $recorder = $this->kernel->getContainer()->get(ExceptionRecorder::class);
        self::assertInstanceOf(ExceptionRecorder::class, $recorder);

        return $recorder;
    }

    private function logger(): RecordingLogger
    {
        $logger = $this->kernel->getContainer()->get(RecordingLogger::class);
        self::assertInstanceOf(RecordingLogger::class, $logger);

        return $logger;
    }
}
