<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Integration\Checker;

use Closure;
use GardenManager\Platform\Authz\Checker\PrincipalActivityState;
use GardenManager\Platform\Authz\Checker\PrincipalActivityUnavailable;
use GardenManager\Platform\Authz\Checker\ValkeyPrincipalActivity;
use GardenManager\Platform\Authz\Tests\Fixture\TestValkey;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Redis;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ValkeyPrincipalActivity::class)]
final class ValkeyPrincipalActivityTest extends TestCase
{
    private Redis $valkey;
    private Principal $alice;

    protected function setUp(): void
    {
        $this->valkey = TestValkey::connection();
        $this->alice = Principal::user(Uuid::v4());
    }

    protected function tearDown(): void
    {
        $this->valkey->del(ValkeyPrincipalActivity::key($this->alice));
        $this->valkey->close();
    }

    public function testAPrincipalWithoutActivityHasNoTenantAndNoWrite(): void
    {
        self::assertEquals(new PrincipalActivityState(), new ValkeyPrincipalActivity($this->valkey)->read($this->alice));
    }

    public function testKeepsTheLastTenantAndTheEndOfTheWriteWindowForADay(): void
    {
        $activity = new ValkeyPrincipalActivity($this->valkey);
        $tenant = new Ulid();

        $activity->enterTenant($this->alice, new Ulid());
        $activity->enterTenant($this->alice, $tenant);
        $activity->recordWrite($this->alice, 1798020000.25);

        self::assertEquals(new PrincipalActivityState($tenant->toBase32(), 1798020000.25), $activity->read($this->alice));
        self::assertSame('authz:principal:' . $this->alice, ValkeyPrincipalActivity::key($this->alice));
        $ttl = $this->valkey->ttl(ValkeyPrincipalActivity::key($this->alice));
        self::assertIsInt($ttl);
        self::assertGreaterThan(ValkeyPrincipalActivity::TTL - 10, $ttl);
        self::assertLessThanOrEqual(ValkeyPrincipalActivity::TTL, $ttl);
    }

    /**
     * @return iterable<string, array{Closure(): Redis}>
     */
    public static function unreachableConnections(): iterable
    {
        yield 'a connection' => [TestValkey::unreachable(...)];
        yield 'a lazy connection of Symfony Cache' => [TestValkey::unreachableLazily(...)];
    }

    /**
     * @param Closure(): Redis $connection
     */
    #[DataProvider('unreachableConnections')]
    public function testAValkeyItCannotReachIsUnavailable(Closure $connection): void
    {
        $activity = new ValkeyPrincipalActivity($connection());

        self::assertTrue($this->unavailable(fn() => $activity->read($this->alice)));
        self::assertTrue($this->unavailable(function () use ($activity): void {
            $activity->enterTenant($this->alice, new Ulid());
        }));
        self::assertTrue($this->unavailable(function () use ($activity): void {
            $activity->recordWrite($this->alice, 1.0);
        }));
    }

    private function unavailable(Closure $call): bool
    {
        try {
            $call();
        } catch (PrincipalActivityUnavailable) {
            return true;
        }

        return false;
    }
}
