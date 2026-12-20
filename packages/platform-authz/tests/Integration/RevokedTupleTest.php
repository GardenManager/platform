<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Integration;

use GardenManager\Platform\Authz\Consistency;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\OpenFgaSettings;
use GardenManager\Platform\Authz\Tests\Fixture\TestOpenFga;
use GardenManager\Platform\Authz\TupleKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * What a Check answers after a tuple was deleted or written, with OpenFGA as Compose runs it: a check cache of 10 s
 * and a cache controller of 1 s. A check of the default consistency keeps the earlier answer until a Check of the
 * store let the controller find the write, at least a second after its last look, and the controller dropped the
 * answer; one of higher consistency gives the new answer at once and replaces the cached one.
 */
#[CoversClass(OpenFgaClient::class)]
final class RevokedTupleTest extends TestCase
{
    private const float CONTROLLER_TTL = 1.0;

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

    public function testARevokedTupleStillAllowsADefaultCheckButNotOneOfHigherConsistency(): void
    {
        $this->client->write([$this->member]);
        self::assertTrue($this->client->check($this->question));

        $this->client->write(deletes: [$this->member]);

        self::assertTrue($this->client->check($this->question), 'The default check answers from the cache of OpenFGA.');
        self::assertFalse($this->client->check($this->question, Consistency::HigherConsistency));
        self::assertFalse($this->client->check($this->question), 'The check of higher consistency replaced the cached answer.');
    }

    public function testAGrantedTupleStillDeniesADefaultCheckButNotOneOfHigherConsistency(): void
    {
        self::assertFalse($this->client->check($this->question));

        $this->client->write([$this->member]);

        self::assertFalse($this->client->check($this->question), 'The default check answers from the cache of OpenFGA.');
        self::assertTrue($this->client->check($this->question, Consistency::HigherConsistency));
        self::assertTrue($this->client->check($this->question));
    }

    public function testUnderChecksTheStaleAnswerOfARevokedTupleEndsAboutASecondAfterTheRevoke(): void
    {
        $this->client->write([$this->member]);
        self::assertTrue($this->client->check($this->question));
        $revoked = self::now();
        $this->client->write(deletes: [$this->member]);

        $stale = $this->secondsUntilDenied($revoked, 10.0);

        self::assertLessThan(3 * self::CONTROLLER_TTL, $stale, sprintf('The revoked tuple still allowed the check after %.1f s.', $stale));
    }

    public function testAfterASecondWithoutChecksTheFirstCheckOfARevokedTupleIsStillStale(): void
    {
        $this->client->write([$this->member]);
        self::assertTrue($this->client->check($this->question));
        $this->client->write(deletes: [$this->member]);
        usleep((int) (1.5 * self::CONTROLLER_TTL * 1e6));

        $first = self::now();
        self::assertTrue($this->client->check($this->question), 'The first check after an idle second answers from the cache of OpenFGA.');

        self::assertLessThan(self::CONTROLLER_TTL, $this->secondsUntilDenied($first, 5.0));
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    private function secondsUntilDenied(float $since, float $limit): float
    {
        do {
            $allowed = $this->client->check($this->question);
            $seconds = self::now() - $since;
            if ($allowed) {
                usleep(50_000);
            }
        } while ($allowed && $seconds < $limit);

        return $allowed ? self::fail(sprintf('The revoked tuple still allowed the check after %.1f s.', $seconds)) : $seconds;
    }
}
