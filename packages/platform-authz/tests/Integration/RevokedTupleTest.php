<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Integration;

use GardenManager\Platform\Authz\CheckCache;
use GardenManager\Platform\Authz\Consistency;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\OpenFgaSettings;
use GardenManager\Platform\Authz\Tests\Fixture\TestOpenFga;
use GardenManager\Platform\Authz\TupleKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * What a Check answers after a tuple was deleted or written, with the check cache of OpenFGA on for 10 s as Compose
 * runs it: a check of the default consistency keeps the earlier answer within the cache window, one of higher
 * consistency gives the new answer at once and replaces the cached one.
 */
#[CoversClass(OpenFgaClient::class)]
#[CoversClass(CheckCache::class)]
final class RevokedTupleTest extends TestCase
{
    private const float SERVER_CACHE_TTL = 10.0;

    private OpenFgaSettings $settings;
    private OpenFgaClient $client;
    private TupleKey $member;
    private TupleKey $question;

    protected function setUp(): void
    {
        $this->settings = TestOpenFga::stores()->create('platform-authz-revoke', TestOpenFga::model());
        $this->client = TestOpenFga::client($this->settings);
        $this->member = new TupleKey('user:alice', 'member', 'tenant:t1');
        $this->question = new TupleKey('user:alice', 'can_view_tenant', 'tenant:t1');
    }

    protected function tearDown(): void
    {
        TestOpenFga::stores()->delete($this->settings);
    }

    public function testARevokedTupleStillAllowsADefaultCheckWithinTheCacheWindowButNotOneOfHigherConsistency(): void
    {
        $this->client->write([$this->member]);
        self::assertTrue($this->client->check($this->question));

        $this->client->write(deletes: [$this->member]);

        self::assertTrue($this->client->check($this->question), 'The default check answers from the cache of OpenFGA.');
        self::assertFalse($this->client->check($this->question, Consistency::HigherConsistency));
        self::assertFalse($this->client->check($this->question), 'The check of higher consistency replaced the cached answer.');
    }

    public function testAGrantedTupleStillDeniesADefaultCheckWithinTheCacheWindowButNotOneOfHigherConsistency(): void
    {
        self::assertFalse($this->client->check($this->question));

        $this->client->write([$this->member]);

        self::assertFalse($this->client->check($this->question), 'The default check answers from the cache of OpenFGA.');
        self::assertTrue($this->client->check($this->question, Consistency::HigherConsistency));
        self::assertTrue($this->client->check($this->question));
    }

    public function testTheStaleAnswerOfARevokedTupleEndsWithTheCacheTtlOfOpenFga(): void
    {
        $this->client->write([$this->member]);
        self::assertTrue($this->client->check($this->question));
        $revoked = hrtime(true);
        $this->client->write(deletes: [$this->member]);

        do {
            $allowed = $this->client->check($this->question);
            $stale = (hrtime(true) - $revoked) / 1e9;
            usleep(100_000);
        } while ($allowed && $stale < 2 * self::SERVER_CACHE_TTL);

        self::assertFalse($allowed, sprintf('The revoked tuple still allowed the check after %.1f s.', $stale));
        self::assertGreaterThan(self::SERVER_CACHE_TTL - 2, $stale);
        self::assertLessThan(self::SERVER_CACHE_TTL + 2, $stale);
    }

    public function testTheCheckCacheKeepsARevokedAllowedUntilACheckOfHigherConsistencyReplacesIt(): void
    {
        $cache = new CheckCache($this->client, new ArrayAdapter(), CheckCache::MAX_TTL);
        $this->client->write([$this->member]);
        self::assertTrue($cache->check($this->question));

        $this->client->write(deletes: [$this->member]);

        self::assertTrue($cache->check($this->question));
        self::assertFalse($cache->check($this->question, Consistency::HigherConsistency));
        self::assertFalse($cache->check($this->question));
    }
}
