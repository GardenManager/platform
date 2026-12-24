<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit\Tests\Integration;

use GardenManager\Platform\RateLimit\PlatformRateLimitBundle;
use GardenManager\Platform\RateLimit\RequestLimit;
use GardenManager\Platform\RateLimit\RequestLimits;
use GardenManager\Platform\RateLimit\Tests\Fixture\TestValkey;
use GardenManager\Platform\RateLimit\ValkeyWindowFactory;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Redis;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

#[CoversClass(PlatformRateLimitBundle::class)]
final class PlatformRateLimitBundleTest extends TestCase
{
    private const array REQUESTS = ['limit' => 3, 'by' => 'address', 'without_valkey' => 'allow', 'routes' => ['login']];

    public function testGivesEachLimiterItsServicesUnderItsNameAndPrefix(): void
    {
        $prefix = 'rate-limit-test:' . bin2hex(random_bytes(8)) . ':';
        $container = $this->container(['key_prefix' => $prefix, 'limiters' => ['login-start' => self::REQUESTS, 'emails' => ['limit' => 2, 'seconds' => 3600]]]);

        $limit = $container->get(PlatformRateLimitBundle::LIMIT_PREFIX . 'login-start');
        self::assertInstanceOf(RequestLimit::class, $limit);
        self::assertSame('login-start', $limit->name);
        $emails = $container->get(PlatformRateLimitBundle::FACTORY_PREFIX . 'emails');
        self::assertInstanceOf(ValkeyWindowFactory::class, $emails);
        self::assertSame(3600, $emails->create('alice')->count()->secondsLeft);
        self::assertSame('1', TestValkey::connection()->get($prefix . 'emails:alice'));
        self::assertFalse($container->has(PlatformRateLimitBundle::LIMIT_PREFIX . 'emails'));
        self::assertInstanceOf(RequestLimits::class, $container->get(RequestLimits::class));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidLimiters(): iterable
    {
        yield 'no choice for an outage' => [['a' => ['limit' => 1, 'by' => 'address']], 'needs both "by" and "without_valkey"'];
        yield 'routes without a client' => [['a' => ['limit' => 1, 'routes' => ['login']]], 'with routes needs "by"'];
        yield 'an unknown client' => [['a' => ['limit' => 1, 'by' => 'browser', 'without_valkey' => 'allow']], 'browser'];
        yield 'no limit' => [['a' => ['by' => 'address', 'without_valkey' => 'allow']], 'limit'];
    }

    /**
     * @param array<string, mixed> $limiters
     */
    #[DataProvider('invalidLimiters')]
    public function testRefusesAnIncompleteLimiter(array $limiters, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $this->container(['key_prefix' => 'test:', 'limiters' => $limiters]);
    }

    public function testARouteHasOneLimiter(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('Two limiters count the route "login".');

        $this->container(['key_prefix' => 'test:', 'limiters' => ['a' => self::REQUESTS, 'b' => self::REQUESTS]]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function container(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setDefinition('logger', new Definition(NullLogger::class));
        $container->setDefinition('clock', new Definition(NativeClock::class));
        $container->setDefinition(Redis::class, new Definition(Redis::class)->setFactory([TestValkey::class, 'connection']));
        $extension = new PlatformRateLimitBundle()->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([$config], $container);
        foreach ($container->getDefinitions() as $definition) {
            $definition->setPublic(true);
        }
        $container->compile(true);

        return $container;
    }
}
