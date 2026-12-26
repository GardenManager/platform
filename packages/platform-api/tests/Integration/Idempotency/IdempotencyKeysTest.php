<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Integration\Idempotency;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Api\Idempotency\ExpiredKeys;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeyInProgress;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeyMissing;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use GardenManager\Platform\Api\Idempotency\IdempotencyStore;
use GardenManager\Platform\Api\Idempotency\KeyedRoutes;
use GardenManager\Platform\Api\Idempotency\PurgeExpiredKeysCommand;
use GardenManager\Platform\Api\Idempotency\RecordedAnswers;
use GardenManager\Platform\Api\Idempotency\RecordedRequest;
use GardenManager\Platform\Api\Tests\Fixture\Idempotency\HeaderPrincipal;
use GardenManager\Platform\Api\Tests\Fixture\Idempotency\IdempotencyDatabase;
use GardenManager\Platform\Api\Tests\Fixture\Idempotency\IdempotencyKernel;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Ulid;

#[CoversClass(ExpiredKeys::class)]
#[CoversClass(IdempotencyKeyInProgress::class)]
#[CoversClass(IdempotencyKeyMissing::class)]
#[CoversClass(IdempotencyKeys::class)]
#[CoversClass(IdempotencyStore::class)]
#[CoversClass(KeyedRoutes::class)]
#[CoversClass(PurgeExpiredKeysCommand::class)]
#[CoversClass(RecordedAnswers::class)]
#[CoversClass(RecordedRequest::class)]
final class IdempotencyKeysTest extends TestCase
{
    private IdempotencyKernel $kernel;
    private Connection $owner;

    protected function setUp(): void
    {
        $this->owner = IdempotencyDatabase::reset();
        $this->kernel = new IdempotencyKernel('test', false);
        $this->kernel->boot();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        $this->owner->close();
    }

    public function testARepeatedRequestGetsTheRecordedAnswerAndCreatesNothingMore(): void
    {
        $first = $this->post('/plants', 'rose', 'key-1');
        $repeated = $this->post('/plants', 'rose', 'key-1');

        self::assertSame(201, $first->getStatusCode());
        self::assertNull($first->headers->get(IdempotencyKeys::REPLAYED_HEADER));
        self::assertSame(201, $repeated->getStatusCode());
        self::assertSame($first->getContent(), $repeated->getContent());
        self::assertSame('true', $repeated->headers->get(IdempotencyKeys::REPLAYED_HEADER));
        self::assertSame($first->headers->get('Location'), $repeated->headers->get('Location'));
        self::assertSame($first->headers->get('Content-Type'), $repeated->headers->get('Content-Type'));
        self::assertNull($repeated->headers->get('X-Not-Recorded'));
        self::assertSame(1, $this->plants());
    }

    public function testTheSameKeyWithAnotherBodyIsAProblemAndCreatesNothing(): void
    {
        $this->post('/plants', 'rose', 'key-1');

        $response = $this->post('/plants', 'tulip', 'key-1');

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('idempotency-key-reused', $this->json($response)['type'] ?? null);
        self::assertSame(1, $this->plants());
    }

    public function testTheSameKeyAndBodyOnAnotherPathOrQueryIsAProblem(): void
    {
        $this->post('/plants', 'rose', 'key-1');

        foreach (['/other-plants', '/plants?variety=damask'] as $path) {
            $response = $this->post($path, 'rose', 'key-1');

            self::assertSame(422, $response->getStatusCode(), $path);
            self::assertSame('idempotency-key-reused', $this->json($response)['type'] ?? null, $path);
        }
        self::assertSame(1, $this->plants());
    }

    public function testAnAnswerWithoutAUtf8BodyIsNotRecordedAndItsRetryRunsAgain(): void
    {
        foreach (['/streamed-plants', '/binary-plants'] as $path) {
            $first = $this->post($path, 'rose', 'key-' . $path);
            $retried = $this->post($path, 'rose', 'key-' . $path);

            self::assertSame([201, 201], [$first->getStatusCode(), $retried->getStatusCode()], $path);
            self::assertNull($retried->headers->get(IdempotencyKeys::REPLAYED_HEADER), $path);
        }
        self::assertSame(4, $this->plants());
        self::assertSame(0, $this->owner->fetchOne('SELECT count(*) FROM idempotency_key'));
    }

    public function testAKeyBelongsToItsPrincipal(): void
    {
        $alice = $this->post('/plants', 'rose', 'key-1', 'alice');
        $bob = $this->post('/plants', 'rose', 'key-1', 'bob');

        self::assertNotSame($alice->getContent(), $bob->getContent());
        self::assertNull($bob->headers->get(IdempotencyKeys::REPLAYED_HEADER));
        self::assertSame(2, $this->plants());
    }

    public function testARequestWithoutAKeyIsAProblemAndCreatesNothing(): void
    {
        $response = $this->post('/plants', 'rose');

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('idempotency-key-missing', $this->json($response)['type'] ?? null);
        self::assertSame(0, $this->plants());
    }

    public function testAnExemptRouteIgnoresTheHeader(): void
    {
        $this->post('/plants-without-keys', 'rose', 'key-1');
        $response = $this->post('/plants-without-keys', 'rose', 'key-1');

        self::assertNull($response->headers->get(IdempotencyKeys::REPLAYED_HEADER));
        self::assertSame(2, $this->plants());
    }

    public function testAMalformedKeyIsAProblem(): void
    {
        $response = $this->post('/plants', 'rose', str_repeat('k', IdempotencyKeys::MAX_KEY_LENGTH + 1));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('idempotency-key-invalid', $this->json($response)['type'] ?? null);
        self::assertSame(400, $this->post('/plants', 'rose', 'key with spaces')->getStatusCode());
        self::assertSame(0, $this->plants());
    }

    public function testAFailedRequestLeavesTheKeyFreeForItsRetry(): void
    {
        $failed = $this->post('/plants', 'fail', 'key-1');
        $retried = $this->post('/plants', 'fail', 'key-1');

        self::assertSame(404, $failed->getStatusCode());
        self::assertSame(404, $retried->getStatusCode());
        self::assertNull($retried->headers->get(IdempotencyKeys::REPLAYED_HEADER));
        self::assertSame(0, $this->plants());
        self::assertSame(0, $this->owner->fetchOne('SELECT count(*) FROM idempotency_key'));
    }

    public function testAKeyMayBeUsedAgainAfterTheRetention(): void
    {
        $first = $this->post('/plants', 'rose', 'key-1');
        $this->clock()->sleep(IdempotencyKernel::RETENTION + 1);

        $again = $this->post('/plants', 'tulip', 'key-1');

        self::assertSame(201, $again->getStatusCode());
        self::assertNotSame($first->getContent(), $again->getContent());
        self::assertSame(2, $this->plants());
        self::assertSame(1, $this->owner->fetchOne('SELECT count(*) FROM idempotency_key'));
    }

    public function testAKeyIsReplayedUntilTheRetentionEnds(): void
    {
        $this->post('/plants', 'rose', 'key-1');
        $this->clock()->sleep(IdempotencyKernel::RETENTION - 1);

        self::assertSame('true', $this->post('/plants', 'rose', 'key-1')->headers->get(IdempotencyKeys::REPLAYED_HEADER));
        self::assertSame(1, $this->plants());
    }

    public function testARouteWithoutATransactionCannotTakeKeys(): void
    {
        self::assertSame(500, $this->post('/unprotected', 'rose', 'key-1')->getStatusCode());
        self::assertSame(0, $this->plants());
    }

    public function testAnUnauthenticatedRequestCannotTakeKeys(): void
    {
        self::assertSame(500, $this->post('/plants', 'rose', 'key-1', null)->getStatusCode());
        self::assertSame(0, $this->plants());
    }

    public function testARequestWhoseKeyAnotherOneHoldsPastTheTimeoutIsAProblemAndItsRetryRuns(): void
    {
        $other = IdempotencyDatabase::app();
        $other->beginTransaction();
        $this->claim($other, 'key-1', '2026-12-23 09:00:00+00');

        $response = $this->post('/plants', 'rose', 'key-1');
        $other->rollBack();
        $retried = $this->post('/plants', 'rose', 'key-1');
        $other->close();

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('idempotency-key-in-progress', $this->json($response)['type'] ?? null);
        self::assertSame(201, $retried->getStatusCode());
        self::assertSame(1, $this->plants());
    }

    public function testAnExpiredKeyThatAnotherRequestReplacesIsInProgressToo(): void
    {
        $this->post('/plants', 'rose', 'key-1');
        $this->clock()->sleep(IdempotencyKernel::RETENTION + 1);
        $other = IdempotencyDatabase::app();
        $other->beginTransaction();
        $other->delete('idempotency_key', ['idempotency_key' => 'key-1']);

        $response = $this->post('/plants', 'rose', 'key-1');
        $other->rollBack();
        $other->close();

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(1, $this->plants());
    }

    public function testTheWaitForAKeyLeavesTheLockTimeoutOfTheTransactionAsItWas(): void
    {
        $connection = IdempotencyDatabase::app();
        $connection->beginTransaction();
        $connection->executeStatement("SET LOCAL lock_timeout = '7s'");
        $store = new IdempotencyStore($connection, $this->clock(), IdempotencyKernel::RETENTION, IdempotencyKernel::LOCK_TIMEOUT);

        self::assertNull($store->claim('alice', 'key-1', str_repeat('0', 64)));
        self::assertSame('7s', $connection->fetchOne("SELECT current_setting('lock_timeout')"));
        $connection->rollBack();
        $connection->close();
    }

    public function testAnErasedFieldIsNullInTheRecordedAnswerAndTheKeyStaysUsed(): void
    {
        $answer = $this->json($this->post('/plants', 'rose', 'key-1'));
        $this->post('/plants', 'tulip', 'key-2');
        self::assertIsString($answer['id'] ?? null);
        $connection = IdempotencyDatabase::app();

        $connection->transactional(static function (Connection $connection) use ($answer): void {
            new RecordedAnswers($connection)->erase(Ulid::fromString($answer['id']), 'name');
        });
        $connection->close();

        $repeated = $this->post('/plants', 'rose', 'key-1');
        self::assertSame('true', $repeated->headers->get(IdempotencyKeys::REPLAYED_HEADER));
        self::assertSame(['id' => $answer['id'], 'name' => null], $this->json($repeated));
        self::assertSame('tulip', $this->json($this->post('/plants', 'tulip', 'key-2'))['name'] ?? null);
        self::assertSame(2, $this->plants());
    }

    public function testAnAnswerIsErasedOnlyInATransaction(): void
    {
        $this->expectException(LogicException::class);

        new RecordedAnswers(IdempotencyDatabase::app())->erase(new Ulid(), 'name');
    }

    public function testTheKeysAboutAResourceThatGoesAreDeletedAndNoOther(): void
    {
        $answer = $this->json($this->post('/plants', 'rose', 'key-1'));
        self::assertIsString($answer['id'] ?? null);
        $this->post('/plants', 'tulip', 'key-2');
        $connection = IdempotencyDatabase::app();

        $connection->transactional(static function (Connection $connection) use ($answer): void {
            new RecordedAnswers($connection)->deleteAbout(Ulid::fromString($answer['id']));
        });
        $connection->close();

        self::assertSame(['key-2'], $this->owner->fetchFirstColumn('SELECT idempotency_key FROM idempotency_key'));
    }

    public function testKeysAreDeletedOnlyInATransaction(): void
    {
        $this->expectException(LogicException::class);

        new RecordedAnswers(IdempotencyDatabase::app())->deleteAbout(new Ulid());
    }

    public function testThePurgeDeletesTheKeysPastTheRetentionOnly(): void
    {
        $this->post('/plants', 'rose', 'key-1');
        $this->clock()->sleep(IdempotencyKernel::RETENTION - 1);
        $this->post('/plants', 'tulip', 'key-2');
        $this->clock()->sleep(1);

        $command = new CommandTester(new Application($this->kernel)->find(PurgeExpiredKeysCommand::NAME));

        self::assertSame(0, $command->execute([]));
        self::assertStringContainsString('Deleted 1 expired idempotency keys.', $command->getDisplay());
        self::assertSame(['key-2'], $this->owner->fetchFirstColumn('SELECT idempotency_key FROM idempotency_key'));
    }

    public function testThePurgeDeletesMoreThanOneBatch(): void
    {
        $this->owner->executeStatement(sprintf(<<<'SQL'
            INSERT INTO idempotency_key (id, principal, idempotency_key, fingerprint, created_at)
            SELECT gen_random_uuid(), 'alice', n, '', '2020-01-01' FROM generate_series(1, %d) n
            SQL, ExpiredKeys::BATCH + 1));

        self::assertSame(ExpiredKeys::BATCH + 1, new ExpiredKeys($this->owner, $this->clock(), IdempotencyKernel::RETENTION)->purge());
        self::assertSame(0, $this->owner->fetchOne('SELECT count(*) FROM idempotency_key'));
    }

    private function claim(Connection $connection, string $key, string $createdAt): void
    {
        $connection->insert('idempotency_key', [
            'id' => new Ulid()->toRfc4122(),
            'principal' => 'alice',
            'idempotency_key' => $key,
            'fingerprint' => str_repeat('0', 64),
            'created_at' => $createdAt,
        ]);
    }

    private function post(string $path, string $body, ?string $key = null, ?string $principal = 'alice'): Response
    {
        $request = Request::create($path, 'POST', content: $body);
        if (null !== $key) {
            $request->headers->set(IdempotencyKeys::HEADER, $key);
        }
        if (null !== $principal) {
            $request->headers->set(HeaderPrincipal::HEADER, $principal);
        }
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }

    private function plants(): int
    {
        $count = $this->owner->fetchOne(sprintf('SELECT count(*) FROM %s', IdempotencyDatabase::PLANTS));
        self::assertIsInt($count);

        return $count;
    }

    private function clock(): MockClock
    {
        $clock = $this->kernel->getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);

        return $clock;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        $json = json_decode((string) $response->getContent(), true);
        self::assertIsArray($json);

        /** @var array<string, mixed> $json */
        return $json;
    }
}
