<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit\Tests\Integration;

use GardenManager\Platform\RateLimit\Tests\Fixture\TestValkey;
use GardenManager\Platform\RateLimit\ValkeyWindow;
use GardenManager\Platform\RateLimit\ValkeyWindowFactory;
use GardenManager\Platform\RateLimit\WindowCount;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\RateLimiter\Exception\ReserveNotSupportedException;

#[CoversClass(ValkeyWindow::class)]
#[CoversClass(ValkeyWindowFactory::class)]
#[CoversClass(WindowCount::class)]
final class ValkeyWindowTest extends TestCase
{
    private string $prefix;

    protected function setUp(): void
    {
        $this->prefix = 'rate-limit-test:' . bin2hex(random_bytes(8)) . ':';
    }

    public function testAWindowLetsItsLimitPassAndRefusesTheRest(): void
    {
        $window = $this->factory(2)->create('alice');

        self::assertEquals([new WindowCount(1, 2, 60), new WindowCount(2, 2, 60), new WindowCount(3, 2, 60), new WindowCount(4, 2, 60)], [$window->count(), $window->count(), $window->count(), $window->count()]);
    }

    public function testTheCountTellsTheFirstRefusal(): void
    {
        $told = array_map(static fn(int $count): array => [new WindowCount($count, 2, 60)->exceeded(), new WindowCount($count, 2, 60)->exceededNow()], [2, 3, 4]);

        self::assertSame([[false, false], [true, true], [true, false]], $told);
    }

    public function testEveryConnectionSharesTheWindowAndEveryKeyHasItsOwn(): void
    {
        $this->factory(2)->create('alice')->count();

        self::assertSame(2, $this->factory(2)->create('alice')->count()->count);
        self::assertSame(1, $this->factory(2)->create('bob')->count()->count);
    }

    public function testAWindowEndsAndARefusalDoesNotExtendIt(): void
    {
        $window = $this->factory(1, 1)->create('alice');
        $window->count();
        usleep(600_000);
        self::assertTrue($window->count()->exceeded());
        usleep(500_000);

        self::assertFalse($window->count()->exceeded());
    }

    public function testAKeyWithoutAnExpiryGetsOne(): void
    {
        $redis = TestValkey::connection();
        $redis->set($this->prefix . 'alice', '5');

        self::assertEquals(new WindowCount(6, 2, 60), $this->factory(2)->create('alice')->count());
        self::assertGreaterThan(0, $redis->ttl($this->prefix . 'alice'));
    }

    public function testItIsALimiterOfSymfony(): void
    {
        $limiter = $this->factory(2)->create('alice');
        $now = new MockClock('2026-12-24 12:00:00')->now()->getTimestamp();

        $untouched = $limiter->consume(0);
        self::assertSame([2, true, $now], [$untouched->getRemainingTokens(), $untouched->isAccepted(), $untouched->getRetryAfter()->getTimestamp()]);
        self::assertFalse(TestValkey::connection()->get($this->prefix . 'alice'));

        self::assertTrue($limiter->consume(2)->isAccepted());
        $refused = $limiter->consume();
        self::assertSame([0, false, 2, $now + 60, $now + 60], [$refused->getRemainingTokens(), $refused->isAccepted(), $refused->getLimit(), $refused->getRetryAfter()->getTimestamp(), $refused->getResetAt()?->getTimestamp()]);

        $limiter->reset();
        self::assertTrue($limiter->consume()->isAccepted());

        $this->expectException(ReserveNotSupportedException::class);
        $limiter->reserve();
    }

    public function testAValkeyThatDoesNotCountIsAFailure(): void
    {
        TestValkey::connection()->set($this->prefix . 'alice', 'no number');

        $this->expectExceptionMessageIsOrContains('Valkey did not count');

        $this->factory(2)->create('alice')->count();
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function invalidWindows(): iterable
    {
        yield 'a limit of 0' => [0, 60];
        yield 'a negative limit' => [-1, 60];
        yield 'no length' => [1, 0];
    }

    #[DataProvider('invalidWindows')]
    public function testALimiterNeedsALimitAndALength(int $limit, int $seconds): void
    {
        $this->expectException(LogicException::class);

        $this->factory($limit, $seconds)->create('alice');
    }

    private function factory(int $limit, int $seconds = 60): ValkeyWindowFactory
    {
        return new ValkeyWindowFactory(TestValkey::connection(), new MockClock('2026-12-24 12:00:00'), $this->prefix, $limit, $seconds);
    }
}
