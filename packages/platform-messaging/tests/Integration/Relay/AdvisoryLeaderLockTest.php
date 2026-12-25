<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Integration\Relay;

use Doctrine\DBAL\Exception as DbalException;
use GardenManager\Platform\Messaging\Relay\AdvisoryLeaderLock;
use GardenManager\Platform\Messaging\Tests\Fixture\OutboxTable;
use GardenManager\Platform\Persistence\System\SystemConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AdvisoryLeaderLock::class)]
final class AdvisoryLeaderLockTest extends TestCase
{
    private SystemConnection $first;
    private SystemConnection $second;

    protected function setUp(): void
    {
        $this->first = OutboxTable::system();
        $this->second = OutboxTable::system();
    }

    protected function tearDown(): void
    {
        $this->first->close();
        $this->second->close();
    }

    public function testOneRelayHoldsTheLockUntilItReleasesIt(): void
    {
        $leader = new AdvisoryLeaderLock($this->first);
        $follower = new AdvisoryLeaderLock($this->second);

        self::assertTrue($leader->acquire());
        self::assertTrue($leader->acquire());
        self::assertFalse($follower->acquire());
        self::assertTrue($leader->held());
        self::assertFalse($follower->held());

        $leader->release();

        self::assertFalse($leader->held());
        self::assertTrue($follower->acquire());
        self::assertFalse($leader->acquire());
    }

    public function testTwoKeysAreTwoLocks(): void
    {
        $relay = new AdvisoryLeaderLock($this->first);
        $starter = new AdvisoryLeaderLock($this->second, AdvisoryLeaderLock::KEY + 1);

        self::assertTrue($relay->acquire());
        self::assertTrue($starter->acquire());
        self::assertTrue($starter->held());

        $relay->release();

        self::assertTrue($starter->held());
        self::assertFalse(new AdvisoryLeaderLock($this->first, AdvisoryLeaderLock::KEY + 1)->acquire());
    }

    public function testTheEndOfTheSessionOfTheLeaderLetsAFollowerTakeOverAndFailsTheCheckOfTheLeader(): void
    {
        $leader = new AdvisoryLeaderLock($this->first);
        $follower = new AdvisoryLeaderLock($this->second);
        self::assertTrue($leader->acquire());
        $pid = $this->first->fetchOne('SELECT pg_backend_pid()');

        self::assertTrue($this->second->fetchOne('SELECT pg_terminate_backend(?)', [$pid]));

        self::assertTrue($this->eventually(static fn(): bool => $follower->acquire()));
        $failure = null;
        try {
            $leader->held();
        } catch (DbalException $exception) {
            $failure = $exception;
        }
        self::assertNotNull($failure, 'The check of a lock whose session ended did not fail.');
        self::assertFalse($leader->held());
        self::assertFalse($this->first->isConnected());
    }

    public function testTheSessionKeepsItsTcpKeepalives(): void
    {
        $leader = new AdvisoryLeaderLock($this->first);
        $leader->acquire();

        self::assertSame(['10', '5', '3'], [
            $this->first->fetchOne('SHOW tcp_keepalives_idle'),
            $this->first->fetchOne('SHOW tcp_keepalives_interval'),
            $this->first->fetchOne('SHOW tcp_keepalives_count'),
        ]);
    }

    public function testResetReleasesTheLock(): void
    {
        $leader = new AdvisoryLeaderLock($this->first);
        self::assertTrue($leader->acquire());

        $leader->reset();

        self::assertTrue(new AdvisoryLeaderLock($this->second)->acquire());
    }

    private function eventually(callable $condition): bool
    {
        for ($attempt = 0; $attempt < 50; ++$attempt) {
            if (true === $condition()) {
                return true;
            }
            usleep(100_000);
        }

        return false;
    }
}
