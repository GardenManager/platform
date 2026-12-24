<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Integration\Checker;

use Closure;
use GardenManager\Platform\Api\Testing\UnansweringServer;
use GardenManager\Platform\Api\Valkey\ValkeyConnection;
use GardenManager\Platform\Authz\Checker\CheckMemo;
use GardenManager\Platform\Authz\Checker\CheckMetrics;
use GardenManager\Platform\Authz\Checker\ConsistencyPolicy;
use GardenManager\Platform\Authz\Checker\OpenFgaPermissionChecker;
use GardenManager\Platform\Authz\Checker\RecentAuthorizationWrites;
use GardenManager\Platform\Authz\Checker\ValkeyPrincipalActivity;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Authz\Exception\PermissionCheckFailed;
use GardenManager\Platform\Authz\Exception\PermissionCheckUnavailable;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\OpenFgaSettings;
use GardenManager\Platform\Authz\Testing\RecordingHttpClient;
use GardenManager\Platform\Authz\Tests\Fixture\RecordingLogger;
use GardenManager\Platform\Authz\Tests\Fixture\TestOpenFga;
use GardenManager\Platform\Authz\Tests\Fixture\TestValkey;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Platform\Tenancy\TenantContext;
use LogicException;
use OpenTelemetry\API\Globals;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Redis;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * The checker against OpenFGA and Valkey: one worker is a memo and a policy, which kernel.reset clears after each
 * request, around one client per worker.
 */
#[CoversClass(OpenFgaPermissionChecker::class)]
#[CoversClass(ConsistencyPolicy::class)]
#[CoversClass(RecentAuthorizationWrites::class)]
#[CoversClass(CheckMetrics::class)]
final class OpenFgaPermissionCheckerTest extends TestCase
{
    private OpenFgaSettings $settings;
    private RecordingHttpClient $http;
    private OpenFgaClient $client;
    private Redis $valkey;
    private TenantContext $tenants;
    private MockClock $clock;
    private RecordingLogger $logger;
    private RecordedMetrics $metrics;
    /** @var list<array{CheckMemo, ConsistencyPolicy}> */
    private array $workers = [];
    private Principal $alice;
    private ObjectReference $north;

    protected function setUp(): void
    {
        $this->settings = TestOpenFga::stores()->create('platform-authz-checker', TestOpenFga::model());
        $this->http = new RecordingHttpClient(HttpClient::create());
        $this->client = new OpenFgaClient($this->http, $this->settings);
        $this->valkey = TestValkey::connection();
        $this->tenants = new TenantContext();
        $this->clock = new MockClock();
        $this->logger = new RecordingLogger();
        $this->metrics = RecordedMetrics::start();
        $this->alice = Principal::user(Uuid::v4());
        $this->north = new ObjectReference('tenant', new Ulid());
        $this->client->write([new TupleKey((string) $this->alice, 'member', (string) $this->north)]);
        $this->http->requests = [];
    }

    protected function tearDown(): void
    {
        $this->metrics->stop();
        $this->valkey->del(ValkeyPrincipalActivity::key($this->alice));
        $this->valkey->close();
        TestOpenFga::stores()->delete($this->settings);
    }

    public function testAnswersACheckOnceARequestAndAgainInTheNextRequestOfTheWorker(): void
    {
        $checker = $this->worker();
        $bob = Principal::user(Uuid::v4());

        self::assertTrue($checker->isGranted($this->alice, 'can_view_tenant', $this->north, false));
        self::assertTrue($checker->isGranted($this->alice, 'can_view_tenant', $this->north, false));
        self::assertFalse($checker->isGranted($bob, 'can_view_tenant', $this->north, false));
        self::assertFalse($checker->isGranted($bob, 'can_view_tenant', $this->north, false));
        self::assertCount(2, $this->checks());

        $this->endRequest();
        self::assertTrue($checker->isGranted($this->alice, 'can_view_tenant', $this->north, false));
        self::assertCount(3, $this->checks());
        $this->valkey->del(ValkeyPrincipalActivity::key($bob));
    }

    public function testAnAccessChangeIsCheckedWithHigherConsistencyEvenAfterADefaultAnswer(): void
    {
        $checker = $this->worker();
        $checker->isGranted($this->alice, 'can_view_tenant', $this->north, false);
        $this->endRequest();

        $checker->isGranted($this->alice, 'can_view_tenant', $this->north, false);
        $checker->isGranted($this->alice, 'can_view_tenant', $this->north, true);
        $checker->isGranted($this->alice, 'can_view_tenant', $this->north, true);
        $checker->isGranted($this->alice, 'can_view_tenant', $this->north, false);

        self::assertSame(['HIGHER_CONSISTENCY', 'MINIMIZE_LATENCY', 'HIGHER_CONSISTENCY'], $this->consistencies());
    }

    public function testTheFirstCheckInAnotherTenantIsCheckedWithHigherConsistencyInEveryWorker(): void
    {
        $south = new ObjectReference('tenant', new Ulid());
        $first = $this->worker();
        $second = $this->worker();

        $first->isGranted($this->alice, 'can_view_tenant', $this->north, false);
        $second->isGranted($this->alice, 'can_view_tenant', $this->north, false);
        $second->isGranted($this->alice, 'can_view_tenant', $south, false);
        $this->endRequest();
        $first->isGranted($this->alice, 'can_view_tenant', $south, false);
        $first->isGranted($this->alice, 'can_view_tenant', $this->north, false);

        self::assertSame(['HIGHER_CONSISTENCY', 'MINIMIZE_LATENCY', 'HIGHER_CONSISTENCY', 'MINIMIZE_LATENCY', 'HIGHER_CONSISTENCY'], $this->consistencies());
    }

    public function testThePrincipalOfAnAuthorizationWriteIsCheckedWithHigherConsistencyForTheWindowInEveryWorker(): void
    {
        $writer = $this->worker();
        $reader = $this->worker();
        $writer->isGranted($this->alice, 'can_view_tenant', $this->north, false);
        $this->endRequest();

        $writer->isGranted($this->alice, 'can_view_tenant', $this->north, false);
        $this->writes(0)->record($this->alice);
        $writer->isGranted($this->alice, 'can_view_tenant', $this->north, false);
        $this->clock->sleep(ConsistencyPolicy::OWN_WRITE_WINDOW - 1);
        $reader->isGranted($this->alice, 'can_view_tenant', $this->north, false);
        $this->endRequest();
        $this->clock->sleep(2);
        $reader->isGranted($this->alice, 'can_view_tenant', $this->north, false);

        self::assertSame(['HIGHER_CONSISTENCY', 'MINIMIZE_LATENCY', 'HIGHER_CONSISTENCY', 'HIGHER_CONSISTENCY', 'MINIMIZE_LATENCY'], $this->consistencies());
    }

    public function testWithoutValkeyEveryCheckIsAnsweredWithHigherConsistencyAndOneWarning(): void
    {
        $checker = $this->worker(valkey: TestValkey::unreachableLazily());

        self::assertTrue($checker->isGranted($this->alice, 'can_view_tenant', $this->north, false));
        self::assertFalse($checker->isGranted($this->alice, 'admin', $this->north, false));

        self::assertSame(['HIGHER_CONSISTENCY', 'HIGHER_CONSISTENCY'], $this->consistencies());
        self::assertSame(['The checks of {principal} ask for higher consistency: {reason}'], $this->logger->messages(LogLevel::WARNING));
    }

    public function testAValkeyThatDropsPacketsCostsTheChecksOfARequestOneConnectTimeout(): void
    {
        $server = UnansweringServer::droppingConnects();
        $valkey = ValkeyConnection::fromUrl($server->redisUrl());
        $checker = $this->worker(valkey: $valkey);
        $start = hrtime(true);

        try {
            self::assertTrue($checker->isGranted($this->alice, 'can_view_tenant', $this->north, false));
            new ConsistencyPolicy(new ValkeyPrincipalActivity($valkey), $this->tenants, $this->clock, $this->logger)->written($this->alice);
        } finally {
            $server->stop();
        }

        $elapsed = (hrtime(true) - $start) / 1e9;
        self::assertGreaterThan(ValkeyConnection::CONNECT_TIMEOUT * 0.9, $elapsed);
        self::assertLessThan(ValkeyConnection::CONNECT_TIMEOUT * 2, $elapsed);
        self::assertSame(['HIGHER_CONSISTENCY'], $this->consistencies());
        self::assertCount(2, $this->logger->messages(LogLevel::WARNING));
    }

    public function testAnUnreachableOpenFgaDeniesWithAnErrorLog(): void
    {
        $checker = $this->worker(fn(): OpenFgaClient => new OpenFgaClient($this->http, new OpenFgaSettings('http://127.0.0.1:9', $this->settings->storeId, $this->settings->modelId)));

        $failure = $this->failure(fn(): bool => $checker->isGranted($this->alice, 'can_view_tenant', $this->north, true));

        self::assertInstanceOf(PermissionCheckUnavailable::class, $failure);
        self::assertInstanceOf(OpenFgaUnavailable::class, $failure->getPrevious());
        self::assertSame(['OpenFGA did not answer whether {principal} holds {permission} on {object}, which denies it.'], $this->logger->messages(LogLevel::ERROR));
        self::assertSame(['permission' => 'can_view_tenant', 'object' => (string) $this->north], array_intersect_key($this->logger->records[0]['context'] ?? [], ['permission' => 0, 'object' => 0]));
        self::assertSame([['source' => 'openfga', 'outcome' => 'unavailable', 'consistency' => 'higher_consistency']], $this->checkAttributes());
    }

    public function testACheckThatOpenFgaRefusesFailsWithAnErrorLog(): void
    {
        $checker = $this->worker();

        $failure = $this->failure(fn(): bool => $checker->isGranted($this->alice, 'can_fly', $this->north, false));

        self::assertInstanceOf(PermissionCheckFailed::class, $failure);
        self::assertSame(['OpenFGA refused to check whether {principal} holds {permission} on {object}, which denies it.'], $this->logger->messages(LogLevel::ERROR));
    }

    public function testWithoutSettingsEveryCheckIsUnavailable(): void
    {
        $checker = $this->worker(static fn(): never => throw new EnvNotFoundException('Environment variable not found: "OPENFGA_STORE_ID".'));

        $failure = $this->failure(fn(): bool => $checker->isGranted($this->alice, 'can_view_tenant', $this->north, false));

        self::assertInstanceOf(PermissionCheckUnavailable::class, $failure);
        self::assertStringContainsString('OPENFGA_STORE_ID', $failure->getMessage());
        self::assertSame([], $this->http->requests);
    }

    public function testCountsTheChecksByTheirSourceAndOutcome(): void
    {
        $checker = $this->worker();
        $checker->isGranted($this->alice, 'can_view_tenant', $this->north, false);
        $checker->isGranted($this->alice, 'can_view_tenant', $this->north, false);
        $checker->isGranted($this->alice, 'admin', $this->north, false);

        self::assertEqualsCanonicalizing([
            ['source' => 'openfga', 'outcome' => 'allowed', 'consistency' => 'higher_consistency'],
            ['source' => 'memo', 'outcome' => 'allowed'],
            ['source' => 'openfga', 'outcome' => 'denied', 'consistency' => 'minimize_latency'],
        ], $this->checkAttributes());
    }

    public function testHeldAsksOneBatchCheckForThePermissionsTheMemoDoesNotAnswer(): void
    {
        $checker = $this->worker();
        $checker->isGranted($this->alice, 'can_view_tenant', $this->north, false);

        self::assertSame(['can_view_tenant', 'member'], $checker->held($this->alice, $this->north, ['can_view_tenant', 'admin', 'member']));
        self::assertSame(['member'], $checker->held($this->alice, $this->north, ['admin', 'member']));
        self::assertTrue($checker->isGranted($this->alice, 'member', $this->north, false));

        self::assertCount(1, $this->checks());
        self::assertSame(
            [[(string) $this->north . '#admin@' . $this->alice, (string) $this->north . '#member@' . $this->alice]],
            array_map(static fn(array $request): array => self::tuples($request['json']), $this->batchChecks()),
        );
        self::assertSame(['MINIMIZE_LATENCY'], array_map(static fn(array $request): mixed => is_array($request['json']) ? $request['json']['consistency'] ?? null : null, $this->batchChecks()));
        self::assertEqualsCanonicalizing([
            ['value' => 1, 'attributes' => ['source' => 'openfga', 'outcome' => 'allowed', 'consistency' => 'higher_consistency']],
            ['value' => 1, 'attributes' => ['source' => 'openfga', 'outcome' => 'denied', 'consistency' => 'minimize_latency']],
            ['value' => 1, 'attributes' => ['source' => 'openfga', 'outcome' => 'allowed', 'consistency' => 'minimize_latency']],
            ['value' => 3, 'attributes' => ['source' => 'memo', 'outcome' => 'allowed']],
            ['value' => 1, 'attributes' => ['source' => 'memo', 'outcome' => 'denied']],
        ], $this->checkPoints());
    }

    public function testHeldFollowsTheConsistencyPolicyAndRecordsTheTenant(): void
    {
        $checker = $this->worker();
        $south = new ObjectReference('tenant', new Ulid());

        self::assertSame(['member'], $checker->held($this->alice, $this->north, ['admin', 'member']));
        $this->endRequest();
        self::assertSame(['member'], $checker->held($this->alice, $this->north, ['admin', 'member']));
        $this->endRequest();
        self::assertSame([], $checker->held($this->alice, $south, ['admin', 'member']));

        self::assertSame(['HIGHER_CONSISTENCY', 'MINIMIZE_LATENCY', 'HIGHER_CONSISTENCY'], array_map(static fn(array $request): mixed => is_array($request['json']) ? $request['json']['consistency'] ?? null : null, $this->batchChecks()));
    }

    public function testHeldWithoutPermissionsOrWithEveryAnswerRememberedAsksNothing(): void
    {
        $checker = $this->worker();

        self::assertSame([], $checker->held($this->alice, $this->north, []));
        $checker->isGranted($this->alice, 'member', $this->north, false);
        self::assertSame(['member'], $checker->held($this->alice, $this->north, ['member']));

        self::assertSame([], $this->batchChecks());
    }

    public function testABatchCheckThatOpenFgaDoesNotAnswerDeniesEveryPermissionWithAnErrorLog(): void
    {
        $checker = $this->worker(fn(): OpenFgaClient => new OpenFgaClient($this->http, new OpenFgaSettings('http://127.0.0.1:9', $this->settings->storeId, $this->settings->modelId)));

        $failure = $this->failure(fn(): array => $checker->held($this->alice, $this->north, ['admin', 'member']));

        self::assertInstanceOf(PermissionCheckUnavailable::class, $failure);
        self::assertStringStartsWith(sprintf('Which of admin, member %s holds on %s is unknown: ', $this->alice, $this->north), $failure->getMessage());
        self::assertSame(['OpenFGA did not answer which of {permissions} {principal} holds on {object}, which denies them.'], $this->logger->messages(LogLevel::ERROR));
        self::assertSame(['permissions' => 'admin, member', 'object' => (string) $this->north], array_intersect_key($this->logger->records[0]['context'] ?? [], ['permissions' => 0, 'object' => 0]));
        self::assertSame([['value' => 2, 'attributes' => ['source' => 'openfga', 'outcome' => 'unavailable', 'consistency' => 'higher_consistency']]], $this->checkPoints());
    }

    public function testABatchCheckThatOpenFgaRefusesFailsWithAnErrorLog(): void
    {
        $checker = $this->worker();

        $failure = $this->failure(fn(): array => $checker->held($this->alice, $this->north, ['member', 'can_fly']));

        self::assertInstanceOf(PermissionCheckFailed::class, $failure);
        self::assertSame(['OpenFGA refused to check which of {permissions} {principal} holds on {object}, which denies them.'], $this->logger->messages(LogLevel::ERROR));
    }

    /**
     * The checker of one worker, with the memo and the policy that it keeps across requests, on the Valkey of the tests
     * unless $valkey is given.
     *
     * @param (Closure(): OpenFgaClient)|null $client
     */
    private function worker(?Closure $client = null, ?Redis $valkey = null): OpenFgaPermissionChecker
    {
        $memo = new CheckMemo();
        $policy = new ConsistencyPolicy(new ValkeyPrincipalActivity($valkey ?? $this->valkey), $this->tenants, $this->clock, $this->logger);
        $this->workers[] = [$memo, $policy];

        return new OpenFgaPermissionChecker($client ?? fn(): OpenFgaClient => $this->client, $memo, $policy, new CheckMetrics(Globals::meterProvider()), $this->logger);
    }

    /**
     * The hook of the authorization writes in the worker created $index-th.
     */
    private function writes(int $index): RecentAuthorizationWrites
    {
        [$memo, $policy] = $this->workers[$index] ?? throw new LogicException(sprintf('No worker %d was created.', $index));

        return new RecentAuthorizationWrites($policy, $memo);
    }

    /**
     * kernel.reset of every worker.
     */
    private function endRequest(): void
    {
        foreach ($this->workers as [$memo, $policy]) {
            $memo->reset();
            $policy->reset();
        }
    }

    /**
     * @return list<array{method: string, url: string, json: mixed}>
     */
    private function checks(): array
    {
        return array_values(array_filter($this->http->requests, static fn(array $request): bool => str_ends_with($request['url'], '/check')));
    }

    /**
     * @return list<array{method: string, url: string, json: mixed}>
     */
    private function batchChecks(): array
    {
        return array_values(array_filter($this->http->requests, static fn(array $request): bool => str_ends_with($request['url'], '/batch-check')));
    }

    /**
     * The checks of the body of a BatchCheck, such as `tenant:<id>#member@user:<id>`.
     *
     * @return list<string>
     */
    private static function tuples(mixed $body): array
    {
        $checks = is_array($body) && is_array($body['checks'] ?? null) ? $body['checks'] : [];

        return array_values(array_map(static function (mixed $check): string {
            $tuple = is_array($check) && is_array($check['tuple_key'] ?? null) ? $check['tuple_key'] : [];

            return sprintf('%s#%s@%s', is_string($tuple['object'] ?? null) ? $tuple['object'] : '', is_string($tuple['relation'] ?? null) ? $tuple['relation'] : '', is_string($tuple['user'] ?? null) ? $tuple['user'] : '');
        }, $checks));
    }

    /**
     * @return list<mixed>
     */
    private function consistencies(): array
    {
        return array_map(static fn(array $request): mixed => is_array($request['json']) ? $request['json']['consistency'] ?? null : null, $this->checks());
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function checkAttributes(): array
    {
        Telemetry::flush();

        return array_map(static fn(array $point): array => $point['attributes'], $this->metrics->points(CheckMetrics::CHECKS));
    }

    /**
     * @return list<array{value: float|int, attributes: array<array-key, mixed>}>
     */
    private function checkPoints(): array
    {
        Telemetry::flush();

        return $this->metrics->points(CheckMetrics::CHECKS);
    }

    private function failure(Closure $check): Throwable
    {
        try {
            $check();
        } catch (Throwable $exception) {
            return $exception;
        }
        self::fail('The check answered.');
    }
}
