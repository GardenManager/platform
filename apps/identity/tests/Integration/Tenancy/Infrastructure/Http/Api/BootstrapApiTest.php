<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Identity\Tenancy\Infrastructure\Console\BootstrapCellCommand;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\RedeemBootstrapTokenProcessor;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\ConcurrentCallers;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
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
        $this->owner->executeStatement('TRUNCATE bootstrap_audit, cell_bootstrap');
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
        self::assertSame(86400, $this->owner->fetchOne('SELECT extract(epoch FROM expires_at - occurred_at)::int FROM cell_bootstrap CROSS JOIN bootstrap_audit'));
        self::assertFalse(str_contains(json_encode([$cell, $this->audit()], JSON_THROW_ON_ERROR), $token));
        $this->refused(false, 'still active');
        $this->refused(true, 'still active');
        self::assertSame($cell, $this->cell());
        self::assertSame(['issued'], array_column($this->audit(), 'event'));
        self::assertFalse(str_contains(CapturedLog::output(), $token));
        foreach (['identity_app', 'identity_system'] as $role) {
            self::assertFalse($this->owner->fetchOne("SELECT has_table_privilege(?, 'bootstrap_audit', 'UPDATE,DELETE')", [$role]));
        }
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
        self::assertSame(['issued', 'redeemed'], array_column($this->audit(), 'event'));
        self::assertSame($cell['operator_id'], $this->audit()[1]['principal_id'] ?? null);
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
        self::assertSame(['issued', 'reissued', 'redeemed'], array_column($this->audit(), 'event'));
    }

    public function testAnAuditFailureLeavesTheTokenRedeemableAndTheCellWithoutAnOperator(): void
    {
        $client = self::createClient();
        $user = self::verified(Uuid::v4()->toRfc4122());
        self::startSession($client, $user);
        $token = $this->issue();
        $before = $this->cell();
        $this->owner->executeStatement("ALTER TABLE bootstrap_audit ADD CONSTRAINT fail_redemption CHECK (event <> 'redeemed')");
        try {
            $this->redeem($client, $user, $token, 500);
            self::assertSame($before, $this->cell());
            self::assertSame(['issued'], array_column($this->audit(), 'event'));
            self::assertFalse(str_contains(CapturedLog::output(), $token));
        } finally {
            $this->owner->executeStatement('ALTER TABLE bootstrap_audit DROP CONSTRAINT fail_redemption');
        }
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
            self::assertSame(['issued'], array_column($this->audit(), 'event'));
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
        $this->owner->executeStatement('TRUNCATE role_assignment, group_member, tenant_group, invitation, role, membership, tenant, organization_admin, organization, app_user, cell_bootstrap, bootstrap_audit, idempotency_key');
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
        self::assertSame(['issued', 'redeemed'], array_column($this->audit(), 'event'));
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

    /** @return list<array<string, mixed>> */
    private function audit(): array
    {
        return $this->owner->fetchAllAssociative('SELECT * FROM bootstrap_audit ORDER BY occurred_at, id');
    }
}
