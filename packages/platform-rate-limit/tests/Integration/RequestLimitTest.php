<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit\Tests\Integration;

use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Platform\RateLimit\ClientAddress;
use GardenManager\Platform\RateLimit\LimitedBy;
use GardenManager\Platform\RateLimit\RateLimitExceeded;
use GardenManager\Platform\RateLimit\RateLimitMetrics;
use GardenManager\Platform\RateLimit\RequestLimit;
use GardenManager\Platform\RateLimit\RequestLimits;
use GardenManager\Platform\RateLimit\Tests\Fixture\RecordingLogger;
use GardenManager\Platform\RateLimit\Tests\Fixture\TestValkey;
use GardenManager\Platform\RateLimit\ValkeyWindowFactory;
use GardenManager\Platform\RateLimit\WithoutValkey;
use OpenTelemetry\API\Globals;
use OpenTelemetry\SDK\Metrics\MeterProviderInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Redis;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

#[CoversClass(RequestLimit::class)]
#[CoversClass(RequestLimits::class)]
#[CoversClass(RateLimitExceeded::class)]
#[CoversClass(RateLimitMetrics::class)]
#[CoversClass(ClientAddress::class)]
final class RequestLimitTest extends TestCase
{
    private const string PROXY = '172.18.0.2';

    private string $prefix;
    private RecordingLogger $logger;
    private TokenStorage $tokens;
    private RecordedMetrics $metrics;

    protected function setUp(): void
    {
        $this->prefix = 'rate-limit-test:' . bin2hex(random_bytes(8)) . ':';
        $this->logger = new RecordingLogger();
        $this->tokens = new TokenStorage();
        $this->metrics = RecordedMetrics::start();
        Request::setTrustedProxies([self::PROXY], Request::HEADER_X_FORWARDED_FOR);
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], 0);
        $this->metrics->stop();
    }

    public function testRefusesARequestOverTheLimitAndLogsTheFirstWithoutTheAddress(): void
    {
        $limit = $this->limit(LimitedBy::Address);
        $limit->count(self::from('203.0.113.7'));

        foreach ([1, 2] as $_) {
            $refused = self::refusalOf($limit, self::from('203.0.113.7'));
            self::assertSame([429, 60], [$refused?->getStatusCode(), $refused?->getHeaders()['Retry-After'] ?? null]);
        }

        self::assertSame([['warning', 'The limit "{limiter}" of {limit} requests is reached; further ones are refused for {seconds} s.', ['limiter' => 'probe', 'limit' => 1, 'seconds' => 60]]], $this->logger->records);
        self::assertSame([['value' => 2, 'attributes' => ['limiter' => 'probe', 'outcome' => 'refused']]], $this->requests());
        self::assertNull(self::refusalOf($limit, self::from('203.0.113.8')));
    }

    public function testAForwardedAddressCountsOnlyFromATrustedProxy(): void
    {
        $limit = $this->limit(LimitedBy::Address);
        $limit->count(self::from('203.0.113.7', '198.51.100.1'));

        self::assertNotNull(self::refusalOf($limit, self::from('203.0.113.7', '198.51.100.2')), 'a client names another address');
        self::assertNotNull(self::refusalOf($limit, self::from(self::PROXY, '198.51.100.3, 203.0.113.7')), 'the proxy adds the client to what it sent');
        self::assertNull(self::refusalOf($limit, self::from(self::PROXY, '203.0.113.8')));
    }

    public function testAPrincipalCountsByItsIdentifierWhateverItsAddress(): void
    {
        $limit = $this->limit(LimitedBy::Principal);
        $this->tokens->setToken(self::token('alice'));
        $limit->count(self::from('203.0.113.7'));

        self::assertNotNull(self::refusalOf($limit, self::from('203.0.113.8')));
        $this->tokens->setToken(self::token('bob'));
        self::assertNull(self::refusalOf($limit, self::from('203.0.113.7')));
        $this->tokens->setToken(null);
        self::assertNull(self::refusalOf($limit, self::from('203.0.113.7')));
        self::assertNull(self::refusalOf($limit, self::from('203.0.113.7')), 'the firewall answers a request without a principal');
    }

    public function testWithoutValkeyAnOpenLimiterLetsPassAndTells(): void
    {
        $this->limit(LimitedBy::Address, WithoutValkey::Allow, TestValkey::unreachable())->count(self::from('203.0.113.7'));

        self::assertSame(['warning'], array_column($this->logger->records, 0));
        self::assertSame([['value' => 1, 'attributes' => ['limiter' => 'probe', 'outcome' => 'uncounted']]], $this->requests());
    }

    public function testWithoutValkeyAClosedLimiterRefuses(): void
    {
        $limit = $this->limit(LimitedBy::Address, WithoutValkey::Refuse, TestValkey::unreachable());

        try {
            $limit->count(self::from('203.0.113.7'));
            self::fail('The request passed.');
        } catch (ServiceUnavailableHttpException $refused) {
            self::assertSame('The limit "probe" is unavailable.', $refused->getMessage());
        }
        self::assertSame([['value' => 1, 'attributes' => ['limiter' => 'probe', 'outcome' => 'uncounted']]], $this->requests());
    }

    public function testCountsTheMainRequestsOfItsRoutesOnItsSideOfTheFirewall(): void
    {
        $this->tokens->setToken(self::token('alice'));
        $limits = new RequestLimits(['login' => $this->limit(LimitedBy::Address), 'accept' => $this->limit(LimitedBy::Principal)]);

        foreach (['login' => $limits->beforeFirewall(...), 'accept' => $limits->afterFirewall(...)] as $route => $count) {
            $limits->beforeFirewall(self::event($route, HttpKernelInterface::SUB_REQUEST));
            $limits->afterFirewall(self::event($route, HttpKernelInterface::SUB_REQUEST));
            $limits->beforeFirewall(self::event($route));
            $limits->afterFirewall(self::event($route));
            $count(self::event('other'));
            $count(self::event(null));
            try {
                $count(self::event($route));
                self::fail('Not counted: ' . $route);
            } catch (RateLimitExceeded $exceeded) {
                self::assertSame('probe', $exceeded->limiter);
            }
        }
    }

    private function limit(LimitedBy $by, WithoutValkey $withoutValkey = WithoutValkey::Allow, ?Redis $redis = null): RequestLimit
    {
        $windows = new ValkeyWindowFactory($redis ?? TestValkey::connection(), new NativeClock(), $this->prefix, 1, 60);

        return new RequestLimit('probe', $by, $withoutValkey, $windows, new RateLimitMetrics(), $this->logger, $this->tokens);
    }

    /**
     * @return list<array{value: float|int, attributes: array<array-key, mixed>}>
     */
    private function requests(): array
    {
        $provider = Globals::meterProvider();
        self::assertInstanceOf(MeterProviderInterface::class, $provider);
        $provider->forceFlush();

        return $this->metrics->points(RateLimitMetrics::REQUESTS);
    }

    private static function refusalOf(RequestLimit $limit, Request $request): ?RateLimitExceeded
    {
        try {
            $limit->count($request);
        } catch (RateLimitExceeded $exceeded) {
            return $exceeded;
        }

        return null;
    }

    private static function from(string $peer, ?string $forwarded = null): Request
    {
        return Request::create('/', server: ['REMOTE_ADDR' => $peer] + (null === $forwarded ? [] : ['HTTP_X_FORWARDED_FOR' => $forwarded]));
    }

    private static function token(string $name): UsernamePasswordToken
    {
        return new UsernamePasswordToken(new InMemoryUser($name, null), 'main');
    }

    private static function event(?string $route, int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        $request = self::from('203.0.113.7');
        $request->attributes->set('_route', $route);

        return new RequestEvent(new readonly class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        }, $request, $type);
    }
}
