<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Integration\Idempotency;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use GardenManager\Platform\Api\Idempotency\IdempotencyStore;
use GardenManager\Platform\Api\Idempotency\RecordedRequest;
use GardenManager\Platform\Api\Tests\Fixture\Idempotency\HeaderPrincipal;
use GardenManager\Platform\Api\Tests\Fixture\Idempotency\IdempotencyDatabase;
use GardenManager\Platform\Api\Tests\Fixture\Idempotency\IdempotencyKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[CoversClass(IdempotencyKeys::class)]
#[CoversClass(IdempotencyStore::class)]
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

    public function testARequestWithoutAKeyRunsEachTime(): void
    {
        $this->post('/plants', 'rose');
        $this->post('/plants', 'rose');

        self::assertSame(2, $this->plants());
    }

    public function testARouteThatTakesNoKeysIgnoresTheHeader(): void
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
        self::assertSame(201, $this->post('/unprotected', 'rose')->getStatusCode());
    }

    public function testAnUnauthenticatedRequestCannotTakeKeys(): void
    {
        self::assertSame(500, $this->post('/plants', 'rose', 'key-1', null)->getStatusCode());
        self::assertSame(0, $this->plants());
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
