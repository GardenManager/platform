<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use GardenManager\Identity\Tenancy\Infrastructure\Http\ValkeyInvitationLimits;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Platform\RateLimit\RateLimitMetrics;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The limits of a principal on the tokens and the requests of invitations, on the logins, the logouts and the switches of
 * the tenant, with a limit of 2 in Valkey.
 */
#[CoversClass(ValkeyInvitationLimits::class)]
final class RateLimitTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private const array LIMITS = ['INVITATION_TOKENS_PER_USER_AND_MINUTE', 'INVITATION_REQUESTS_PER_USER_AND_MINUTE', 'LOGINS_PER_USER_AND_MINUTE', 'LOGOUTS_PER_USER_AND_MINUTE', 'TENANT_SWITCHES_PER_USER_AND_MINUTE'];

    /** @var array<string, mixed> */
    private array $settings = [];
    private KernelBrowser $client;
    private string $token;
    private Ulid $tenant;

    protected function setUp(): void
    {
        foreach ([...self::LIMITS, 'INVITATION_EMAILS_PER_USER_AND_HOUR', 'REDIS_URL'] as $name) {
            $this->settings[$name] = $_SERVER[$name] ?? null;
        }
        foreach (self::LIMITS as $name) {
            $_SERVER[$name] = $_ENV[$name] = '2';
        }
        $this->client = self::createClient();
        $this->token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Alex Gardener']);
        $this->tenant = StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($this->token), name: 'North plots');
        // The renewal stores the user record as a login does, and counts under no limit.
        self::call($this->client, 'PUT', '/v1/me/session', $this->token);
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        foreach ($this->settings as $name => $value) {
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, non-empty-list<array{string, string, array<string, mixed>|null, int}>}> the limiter and two requests it counts, with their status
     */
    public static function limitedRequests(): iterable
    {
        $token = ['token' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'];
        yield 'the token of an invitation' => ['invitation-token', [
            ['POST', '/v1/me/preview-invitation', $token, 404],
            ['POST', '/v1/me/accept-invitation', $token, 404],
        ]];
        yield 'invitations, refused ones included' => ['invitation-request', [
            ['POST', '/v1/tenants/{tenant}/invitations', ['email' => 'no address'], 422],
            ['POST', '/v1/tenants/{tenant}/invitations/01JFX2C6R8Q4N7V5M3K1H9G0ZB/resend', null, 404],
        ]];
        yield 'the login' => ['login', [
            ['POST', '/v1/me/session', null, 200],
            ['POST', '/v1/me/session', null, 200],
        ]];
        yield 'the logout' => ['logout', [
            ['DELETE', '/v1/me/session', null, 204],
            ['DELETE', '/v1/me/session', null, 204],
        ]];
        yield 'the switch of the tenant' => ['tenant-switch', [
            ['POST', '/v1/tenants/{tenant}/me/session', null, 204],
            ['POST', '/v1/tenants/{tenant}/me/session', null, 204],
        ]];
    }

    /**
     * @param non-empty-list<array{string, string, array<string, mixed>|null, int}> $requests
     */
    #[DataProvider('limitedRequests')]
    public function testARequestOverTheLimitIsAProblemWithTheTimeToWait(string $limiter, array $requests): void
    {
        foreach ($requests as $request) {
            $this->assertAnswers($request, $request[3]);
        }

        foreach ($requests as $request) {
            $metrics = RecordedMetrics::startInRequestWorker();
            try {
                $problem = $this->assertAnswers($request, 429);
                $points = $metrics->points(RateLimitMetrics::REQUESTS);
            } finally {
                $metrics->stop();
            }
            self::assertSame(['too-many-requests', 429], [$problem['type'] ?? null, $problem['status'] ?? null]);
            self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
            $seconds = (int) $this->client->getResponse()->headers->get('Retry-After');
            self::assertGreaterThan(0, $seconds);
            self::assertLessThanOrEqual(60, $seconds);
            self::assertSame([['value' => 1, 'attributes' => ['limiter' => $limiter, 'outcome' => 'refused']]], $points);
        }
        self::assertCount(1, array_filter(CapturedLog::messages('warning'), static fn(string $message): bool => str_contains($message, 'is reached')));
    }

    /**
     * @param non-empty-list<array{string, string, array<string, mixed>|null, int}> $requests
     */
    #[DataProvider('limitedRequests')]
    public function testAnotherPrincipalAtTheSameAddressHasALimitOfItsOwn(string $limiter, array $requests): void
    {
        foreach ([...$requests, $requests[0]] as $index => $request) {
            $this->assertAnswers($request, $index < 2 ? $request[3] : 429);
        }
        $first = $this->token;
        $this->token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        StoredTenants::addOwner(self::getContainer(), $this->tenant, AuthorizationTuples::principalOf($this->token));

        $this->assertAnswers($requests[0], $requests[0][3]);
        $this->token = $first;
        $this->assertAnswers($requests[0], 429);
    }

    public function testARequestThatTheMembershipGateRefusesCountsToo(): void
    {
        $this->token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        $request = ['POST', '/v1/tenants/{tenant}/invitations', ['email' => 'jo@example.com']];

        self::assertSame('tenant-access-revoked', $this->assertAnswers($request, 403)['type'] ?? null);
        $this->assertAnswers($request, 403);

        self::assertSame('too-many-requests', $this->assertAnswers($request, 429)['type'] ?? null);
    }

    public function testTwoInstancesShareTheCount(): void
    {
        $request = ['DELETE', '/v1/me/session', null, 204];
        $this->assertAnswers($request, 204);
        $first = $this->client;
        $first->disableReboot();
        $kernel = $first->getKernel();
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        self::assertNotSame($kernel, $this->client->getKernel());

        $this->assertAnswers($request, 204);
        $this->assertAnswers($request, 429);
    }

    /**
     * @param non-empty-list<array{string, string, array<string, mixed>|null, int}> $requests
     */
    #[DataProvider('limitedRequests')]
    public function testWithoutValkeyEveryRequestPassesTheLimit(string $limiter, array $requests): void
    {
        $_SERVER['REDIS_URL'] = $_ENV['REDIS_URL'] = 'redis://127.0.0.1:9';
        self::ensureKernelShutdown();
        $this->client = self::createClient();

        foreach ([...$requests, $requests[0]] as $request) {
            $this->assertAnswers($request, $request[3]);
        }

        $passed = array_filter(CapturedLog::records(), static fn(array $record): bool => is_array($record['context'] ?? null) && ($record['context']['limiter'] ?? null) === $limiter);
        self::assertSame(['warning', 'warning', 'warning'], array_column($passed, 'level'));
    }

    public function testARefusedEmailCountsInTheMetricOfItsLimit(): void
    {
        $_SERVER['INVITATION_EMAILS_PER_USER_AND_HOUR'] = $_ENV['INVITATION_EMAILS_PER_USER_AND_HOUR'] = '1';
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        $this->assertAnswers(['POST', '/v1/tenants/{tenant}/invitations', ['email' => 'jo@example.com']], 201);
        $metrics = RecordedMetrics::startInRequestWorker();
        try {
            $problem = $this->assertAnswers(['POST', '/v1/tenants/{tenant}/invitations', ['email' => 'kim@example.com']], 429);
            $points = $metrics->points(RateLimitMetrics::REQUESTS);
        } finally {
            $metrics->stop();
        }

        self::assertSame('invitation-limit-reached', $problem['type'] ?? null);
        self::assertSame([['value' => 1, 'attributes' => ['limiter' => 'invitation-sender', 'outcome' => 'refused']]], $points);
    }

    /**
     * @param array{0: string, 1: string, 2: array<string, mixed>|null, 3?: int} $request
     *
     * @return array<array-key, mixed>
     */
    private function assertAnswers(array $request, int $status): array
    {
        $body = self::call($this->client, $request[0], str_replace('{tenant}', (string) $this->tenant, $request[1]), $this->token, $request[2]);
        self::assertSame($status, $this->client->getResponse()->getStatusCode(), $request[0] . ' ' . $request[1]);

        return $body;
    }
}
