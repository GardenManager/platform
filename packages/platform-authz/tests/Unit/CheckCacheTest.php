<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Unit;

use GardenManager\Platform\Authz\CheckCache;
use GardenManager\Platform\Authz\Consistency;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\OpenFgaSettings;
use GardenManager\Platform\Authz\TupleKey;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(CheckCache::class)]
final class CheckCacheTest extends TestCase
{
    private const string STORE = '01KAAAAAAAAAAAAAAAAAAAAAAA';
    private const string MODEL = '01KBBBBBBBBBBBBBBBBBBBBBBB';

    /** @var list<string> */
    private array $answers = [];
    private int $requests = 0;
    private MockClock $clock;
    private ArrayAdapter $pool;
    private TupleKey $tuple;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
        $this->pool = new ArrayAdapter(clock: $this->clock);
        $this->tuple = new TupleKey('user:alice', 'can_view_tenant', 'tenant:t1');
    }

    public function testAnAnswerIsKeptUntilItsTtl(): void
    {
        $cache = $this->cache(5, '{"allowed":true}', '{"allowed":false}');

        self::assertTrue($cache->check($this->tuple));
        $this->clock->sleep(4.9);
        self::assertTrue($cache->check($this->tuple));
        self::assertSame(1, $this->requests);
        $this->clock->sleep(0.2);
        self::assertFalse($cache->check($this->tuple));
        self::assertSame(2, $this->requests);
    }

    public function testADenialIsKeptToo(): void
    {
        $cache = $this->cache(10, '{"allowed":false}');

        self::assertFalse($cache->check($this->tuple));
        self::assertFalse($cache->check($this->tuple));
        self::assertSame(1, $this->requests);
    }

    public function testACheckOfHigherConsistencyAsksOpenFgaAndReplacesTheCachedAnswer(): void
    {
        $cache = $this->cache(10, '{"allowed":true}', '{"allowed":false}');

        self::assertTrue($cache->check($this->tuple));
        self::assertFalse($cache->check($this->tuple, Consistency::HigherConsistency));
        self::assertFalse($cache->check($this->tuple));
        self::assertSame(2, $this->requests);
    }

    public function testAFailureIsNotCached(): void
    {
        $cache = $this->cache(10, 'no json', '{"allowed":true}');

        try {
            $cache->check($this->tuple);
            self::fail('A failed check passed.');
        } catch (OpenFgaUnavailable) {
        }
        self::assertTrue($cache->check($this->tuple));
        self::assertSame(2, $this->requests);
    }

    public function testTheModelAndTheTupleAreTheKey(): void
    {
        $cache = $this->cache(10, '{"allowed":true}', '{"allowed":false}', '{"allowed":false}');
        $otherModel = new CheckCache($this->client(self::STORE, '01KCCCCCCCCCCCCCCCCCCCCCCC'), $this->pool, 10);

        self::assertTrue($cache->check($this->tuple));
        self::assertFalse($otherModel->check($this->tuple));
        self::assertFalse($cache->check(new TupleKey('user:alice', 'can_view_tenant', 'tenant:t2')));
        self::assertTrue($cache->check($this->tuple));
        self::assertSame(3, $this->requests);
    }

    #[TestWith([0])]
    #[TestWith([11])]
    public function testTheTtlIsOneToTenSeconds(int $ttl): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->cache($ttl);
    }

    private function cache(int $ttl, string ...$answers): CheckCache
    {
        $this->answers = array_values($answers);

        return new CheckCache($this->client(self::STORE, self::MODEL), $this->pool, $ttl);
    }

    private function client(string $store, string $model): OpenFgaClient
    {
        $http = new MockHttpClient(function (): MockResponse {
            ++$this->requests;

            return new MockResponse(array_shift($this->answers) ?? throw new InvalidArgumentException('No answer is left.'));
        });

        return new OpenFgaClient($http, new OpenFgaSettings('http://openfga:8080', $store, $model));
    }
}
