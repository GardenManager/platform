<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Identity\Tenancy\Infrastructure\Console\BootstrapCellCommand;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\RedeemBootstrapTokenProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxTenancyEvents;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\ConcurrentCallers;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredCell;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Audit\AccessAuditEmitter;
use GardenManager\Platform\Audit\AuditEmitter;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

#[CoversClass(BootstrapCellCommand::class)]
#[CoversClass(RedeemBootstrapTokenProcessor::class)]
final class BootstrapApiTest extends WebTestCase
{
    use ApiRequests;
    use ConcurrentCallers;
    use RecordsSpans;
    use SelfSignUp;

    private const string ISSUED = 'create by service:cell-bootstrap';
    private const string PATH = '/v1/me/redeem-bootstrap-token';
    private Connection $owner;
    private string $namespace;

    protected function setUp(): void
    {
        parent::setUp();
        $url = $_SERVER['MIGRATIONS_DATABASE_URL'] ?? null;
        $namespace = $_SERVER['CELL_NAMESPACE'] ?? null;
        self::assertIsString($url);
        self::assertIsString($namespace);
        $this->namespace = $namespace;
        $this->owner = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        $_SERVER['CELL_NAMESPACE'] = $_ENV['CELL_NAMESPACE'] = $this->namespace;
        StoredCell::remove();
        $this->owner->close();
        self::selfSignUp(true);
        parent::tearDown();
    }

    public function testTheCommandPrintsOnceAndOnlyTheHashAndExpiryAreStored(): void
    {
        $token = $this->issue();
        $cell = $this->cell();
        self::assertSame($this->namespace, $cell['cell_namespace']);
        self::assertTrue(hash_equals(hash('sha256', $token), (string) $cell['token_hash']));
        self::assertNull($cell['operator_id']);
        $issued = $this->events()[0] ?? self::fail('The issue was not recorded.');
        self::assertInstanceOf(stdClass::class, $issued->data);
        self::assertInstanceOf(stdClass::class, $issued->data->after);
        self::assertIsString($issued->data->after->expiresAt);
        self::assertIsString($issued->time);
        self::assertEqualsWithDelta(86400, new DateTimeImmutable($issued->data->after->expiresAt)->getTimestamp() - new DateTimeImmutable($issued->time)->getTimestamp(), 1);
        self::assertEquals(['cellNamespace' => $this->namespace, 'tokenHash' => AuditEmitter::MASKED, 'expiresAt' => $issued->data->after->expiresAt, 'operatorId' => null], (array) $issued->data->after);
        foreach ([$token, (string) $cell['token_hash']] as $secret) {
            self::assertFalse(str_contains(json_encode($this->events(), JSON_THROW_ON_ERROR), $secret));
        }
        self::assertSame([StatusCode::STATUS_UNSET], $this->commandStatuses());
        $this->refused(false, 'still active');
        $this->refused(true, 'still active');
        self::assertSame([StatusCode::STATUS_UNSET, StatusCode::STATUS_ERROR, StatusCode::STATUS_ERROR], $this->commandStatuses());
        self::assertSame($cell, $this->cell());
        self::assertSame([self::ISSUED], $this->audit());
        self::assertFalse(str_contains(CapturedLog::output(), $token));
    }

    public function testLoginAloneNeverGrantsOperatorAndOnlyTheVerifiedOperatorCanCreateInAnInviteOnlyCell(): void
    {
        self::selfSignUp(false);
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        $user = self::verified($subject);
        $other = self::verified(Uuid::v4()->toRfc4122());
        self::startSession($client, $user);
        $name = ['name' => 'New Orchard'];
        self::call($client, 'POST', '/v1/organizations', $user, $name);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->owner->fetchOne('SELECT count(*) FROM cell_bootstrap'));
        $token = $this->issue();
        self::startSession($client, $other);
        self::assertNull($this->cell()['operator_id']);
        $this->redeem($client, null, $token, 401);
        $this->redeem($client, $user, $token, 204);
        $cell = $this->cell();
        self::assertSame(self::principalIdOf($subject)->toRfc4122(), $cell['operator_id']);
        self::assertNull($cell['token_hash']);
        $this->redeem($client, $user, $token, 400);
        $this->redeem($client, $other, $token, 400);
        $this->refused(false, 'already has an operator');
        $this->refused(true, 'already has an operator');
        self::assertSame($cell, $this->cell());
        self::assertSame([self::ISSUED, 'update by user:' . $cell['operator_id']], $this->audit());
        $redeemed = $this->events()[1] ?? self::fail('The redemption was not recorded.');
        self::assertInstanceOf(stdClass::class, $redeemed->data);
        self::assertEquals([(object) ['tokenHash' => AuditEmitter::MASKED, 'operatorId' => null], (object) ['tokenHash' => null, 'operatorId' => $cell['operator_id']]], [$redeemed->data->before, $redeemed->data->after]);
        $this->assertTheOperatorIsGranted(self::principalIdOf($subject));
        self::assertFalse(str_contains(CapturedLog::output(), $token));
        self::call($client, 'POST', '/v1/organizations', $other, $name);
        self::assertResponseStatusCodeSame(403);
        self::call($client, 'POST', '/v1/organizations', StubOidcProvider::accessToken($subject), $name);
        self::assertResponseStatusCodeSame(403);
        self::call($client, 'POST', '/v1/me/sign-up', $user);
        self::assertResponseStatusCodeSame(403);
        self::call($client, 'POST', '/v1/organizations', $user, $name);
        self::assertResponseStatusCodeSame(201);
    }

    public function testUnknownExpiredAndReplacedTokensGrantNothing(): void
    {
        $client = self::createClient();
        $user = self::verified(Uuid::v4()->toRfc4122());
        $token = $this->issue();
        $this->redeem($client, $user, $token, 404);
        self::startSession($client, $user);
        $this->redeem($client, $user, bin2hex(random_bytes(32)), 400);
        self::assertNull($this->cell()['operator_id']);
        $this->owner->executeStatement("UPDATE cell_bootstrap SET expires_at = now() - interval '1 second'");
        $this->redeem($client, $user, $token, 400);
        self::assertNull($this->cell()['operator_id']);
        $this->refused(false, '--reissue');
        $replacement = $this->issue(true);
        $this->redeem($client, $user, $token, 400);
        self::assertNull($this->cell()['operator_id']);
        $this->redeem($client, $user, $replacement, 204);
        self::assertSame([self::ISSUED, 'update by service:cell-bootstrap', 'update by user:' . $this->cell()['operator_id']], $this->audit());
    }

    public function testAnAuditFailureLeavesTheTokenRedeemableAndTheCellWithoutAnOperator(): void
    {
        $client = self::createClient();
        $user = self::verified(Uuid::v4()->toRfc4122());
        self::startSession($client, $user);
        $token = $this->issue();
        $before = $this->cell();
        TenancyRows::withoutOutboxRows(function () use ($client, $user, $token): void {
            $this->redeem($client, $user, $token, 500);
        });
        self::assertSame($before, $this->cell());
        self::assertSame([self::ISSUED], $this->audit());
        self::assertFalse(str_contains(CapturedLog::output(), $token));
        $this->redeem($client, $user, $token, 204);
    }

    public function testTheLimitSpansKernelsButNotUsersAndPreventsRedemption(): void
    {
        $client = self::createClient();
        $user = self::verified(Uuid::v4()->toRfc4122());
        $other = self::verified(Uuid::v4()->toRfc4122());
        self::startSession($client, $user);
        self::startSession($client, $other);
        $token = $this->issue();
        for ($i = 0; $i < 5; ++$i) {
            $this->redeem($client, $user, bin2hex(random_bytes(32)), 400);
        }
        $this->redeem($client, $user, $token, 429);
        self::assertGreaterThan(0, (int) $client->getResponse()->headers->get('Retry-After'));
        self::assertSame('too-many-requests', self::body($client)['type'] ?? null);
        self::assertNull($this->cell()['operator_id']);
        $this->redeem($client, $other, $token, 204);
    }

    public function testAFailedLimiterCannotGrantTheOperator(): void
    {
        $token = $this->issue();
        $subject = Uuid::v4()->toRfc4122();
        StoredTenants::storeUser(self::getContainer(), self::principalIdOf($subject));
        self::ensureKernelShutdown();
        $url = $_SERVER['REDIS_URL'] ?? null;
        self::assertIsString($url);
        $_SERVER['REDIS_URL'] = $_ENV['REDIS_URL'] = 'redis://127.0.0.1:1';
        try {
            $this->redeem(self::createClient(), self::verified($subject), $token, 503);
            self::assertNull($this->cell()['operator_id']);
            self::assertSame([self::ISSUED], $this->audit());
        } finally {
            $_SERVER['REDIS_URL'] = $_ENV['REDIS_URL'] = $url;
        }
    }

    public function testAChangedNamespaceCannotReplaceOrRedeemTheToken(): void
    {
        $token = $this->issue();
        $cell = $this->cell();
        self::ensureKernelShutdown();
        $_SERVER['CELL_NAMESPACE'] = $_ENV['CELL_NAMESPACE'] = Uuid::v4()->toRfc4122();
        $client = self::createClient();
        $this->refused(true, 'differs');
        $user = self::verified(Uuid::v4()->toRfc4122());
        self::startSession($client, $user);
        $this->redeem($client, $user, $token, 400);
        self::assertSame($cell, $this->cell());
    }

    public function testAnEmptyCellCanRedeemWithTheNamespaceTheCommandGenerated(): void
    {
        self::assertSame('identity_test', $this->owner->getDatabase());
        // Other tests may already have committed users and organizations in the randomized suite.
        $this->owner->executeStatement('TRUNCATE role_assignment, group_member, tenant_group, invitation, role, membership, tenant, organization_admin, organization, app_user, cell_bootstrap, idempotency_key');
        $_SERVER['CELL_NAMESPACE'] = $_ENV['CELL_NAMESPACE'] = '';
        $token = $this->issue();
        $namespace = $this->cell()['cell_namespace'];
        self::assertInstanceOf(\Symfony\Component\Uid\UuidV4::class, Uuid::fromString($namespace));

        self::ensureKernelShutdown();
        $_SERVER['CELL_NAMESPACE'] = $_ENV['CELL_NAMESPACE'] = $namespace;
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        $user = self::verified($subject);
        self::startSession($client, $user);
        $this->redeem($client, $user, $token, 204);
        self::assertSame(self::principalIdOf($subject)->toRfc4122(), $this->cell()['operator_id']);
        self::assertFalse(str_contains(CapturedLog::output(), $token));
    }

    public function testNoGenerationWithAnExistingUserAndNoReissueWithoutAnOriginal(): void
    {
        $this->refused(true, 'no bootstrap token');
        StoredTenants::storeUser(self::getContainer(), Uuid::v4());
        self::ensureKernelShutdown();
        $_SERVER['CELL_NAMESPACE'] = $_ENV['CELL_NAMESPACE'] = '';
        $this->refused(false, 'original CELL_NAMESPACE');
        self::ensureKernelShutdown();
        $_SERVER['CELL_NAMESPACE'] = $_ENV['CELL_NAMESPACE'] = new \Symfony\Component\Uid\NilUuid()->toRfc4122();
        $this->refused(false, 'non-nil UUID');
        self::assertSame([], $this->audit());
    }

    public function testTwoUsersRedeemingConcurrentlyLeaveExactlyOneOperator(): void
    {
        $token = $this->issue();
        $subjects = [Uuid::v4()->toRfc4122(), Uuid::v4()->toRfc4122()];
        foreach ($subjects as $subject) {
            StoredTenants::storeUser(self::getContainer(), self::principalIdOf($subject));
        }
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        $answers = self::race(
            $connection,
            $transaction,
            static fn(Connection $connection): int|string => $connection->executeStatement('LOCK TABLE cell_bootstrap IN EXCLUSIVE MODE'),
            self::PATH,
            $subjects,
            ['{}'],
            json_encode(['token' => $token], JSON_THROW_ON_ERROR),
        );
        self::assertEqualsCanonicalizing([204, 400], array_column($answers, 'status'));
        foreach ($answers as $i => $answer) {
            if (204 === $answer['status']) {
                self::assertSame([self::principalIdOf($subjects[$i] ?? throw new \LogicException())->toRfc4122()], $this->owner->fetchFirstColumn('SELECT operator_id FROM cell_bootstrap'));
            } else {
                self::assertSame('bootstrap-token-invalid', $answer['body']['type'] ?? null);
            }
        }
        self::assertSame([self::ISSUED, 'update by user:' . $this->cell()['operator_id']], $this->audit());
    }

    private static function verified(string $subject): string
    {
        return StubOidcProvider::accessToken($subject, ['email' => 'operator@example.com', 'email_verified' => true]);
    }

    private function redeem(KernelBrowser $client, ?string $user, #[\SensitiveParameter] string $token, int $status): void
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => 'repeat'];
        if (null !== $user) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $user;
        }
        $client->request('POST', self::PATH, server: $server, content: json_encode(['token' => $token], JSON_THROW_ON_ERROR));
        self::assertSame($status, $client->getResponse()->getStatusCode());
        if (204 === $status) {
            self::assertSame('', $client->getResponse()->getContent());
        } else {
            self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
            self::assertSame($status, self::body($client)['status'] ?? null);
            if (400 === $status) {
                self::assertSame('bootstrap-token-invalid', self::body($client)['type'] ?? null);
            }
        }
    }

    private function issue(bool $reissue = false): string
    {
        $command = $this->command();
        self::assertSame(0, $command->execute(['--reissue' => $reissue]));
        $pattern = '/^CELL_NAMESPACE=' . preg_quote($this->cell()['cell_namespace'], '/') . '\R([a-f0-9]{64})\R?$/D';
        self::assertSame(1, preg_match($pattern, $command->getDisplay(), $matches));

        return $matches[1] ?? throw new \LogicException('The command did not print a token.');
    }

    private function refused(bool $reissue, string $reason): void
    {
        $command = $this->command();
        self::assertSame(1, $command->execute(['--reissue' => $reissue]));
        self::assertTrue(str_contains($command->getDisplay(), $reason));
        self::assertFalse(1 === preg_match('/[a-f0-9]{64}/', $command->getDisplay()));
    }

    /**
     * The status of the span of each run of the command, in their order.
     *
     * @return list<string>
     */
    private function commandStatuses(): array
    {
        $runs = array_filter($this->recordedSpans()->spans(), static fn(SpanDataInterface $span): bool => 'identity:cell:bootstrap' === $span->getName());

        return array_values(array_map(static fn(SpanDataInterface $span): string => $span->getStatus()->getCode(), $runs));
    }

    private function command(): CommandTester
    {
        self::getContainer();
        self::assertNotNull(self::$kernel);

        return new CommandTester(new Application(self::$kernel)->find('identity:cell:bootstrap'));
    }

    /** @return array{cell_namespace: string, token_hash: ?string, operator_id: ?string} */
    private function cell(): array
    {
        $row = $this->owner->fetchAssociative('SELECT * FROM cell_bootstrap');
        self::assertIsArray($row);

        /** @var array{cell_namespace: string, token_hash: ?string, operator_id: ?string} $row */
        return $row;
    }

    /**
     * What the audit log of the cell records of the bootstrap: the action and the actor of each change, in their order.
     *
     * @return list<string>
     */
    private function audit(): array
    {
        return array_map(static function (stdClass $event): string {
            self::assertInstanceOf(stdClass::class, $event->data);
            self::assertIsString($event->data->action);
            self::assertIsString($event->actor);

            return $event->data->action . ' by ' . $event->actor;
        }, $this->events());
    }

    /**
     * The audit events of the bootstrap in the outbox, each valid against its contract and without a tenant.
     *
     * @return list<stdClass&object{actor: mixed, time: mixed, data: mixed}>
     */
    private function events(): array
    {
        $events = [];
        foreach ($this->owner->fetchFirstColumn("SELECT payload FROM outbox WHERE type = ? AND payload#>>'{data,resourceType}' = 'identity.cell-bootstrap' ORDER BY position", [AuditEmitter::CELL_TYPE]) as $payload) {
            self::assertIsString($payload);
            $event = json_decode($payload, flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $event);
            new EventContract(dirname(__DIR__, 8) . '/contracts/events', AuditEmitter::CELL_TYPE)->assertProduced($event);
            /** @var stdClass&object{actor: mixed, time: mixed, data: mixed} $event */
            $events[] = $event;
        }

        return $events;
    }

    /**
     * The redemption granted the operator in OpenFGA, reported it as a fact of the cell and recorded it in its audit log.
     */
    private function assertTheOperatorIsGranted(Uuid $operator): void
    {
        $user = 'user:' . $operator->toRfc4122();
        $cell = 'cell:' . $this->namespace;
        self::assertTrue(TupleReads::holds(self::getContainer(), $user, 'can_view_audit_log', $cell));
        $written = [];
        foreach (TenancyRows::eventsOf($operator) as $row) {
            $event = json_decode($row['payload'], flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $event);
            new EventContract(dirname(__DIR__, 8) . '/contracts/events', $row['type'])->assertProduced($event);
            self::assertNull($row['tenant_id']);
            $written[$row['type']][] = $event->data ?? null;
        }
        self::assertEquals([(object) ['cellId' => $this->namespace, 'userId' => $operator->toRfc4122()]], $written[OutboxTenancyEvents::CELL_OPERATOR_GRANTED] ?? null);
        self::assertEquals([(object) ['change' => 'grant', 'subject' => $user, 'relation' => 'operator', 'object' => $cell]], $written[AccessAuditEmitter::CELL_PERMISSION_CHANGED] ?? null);
    }
}
