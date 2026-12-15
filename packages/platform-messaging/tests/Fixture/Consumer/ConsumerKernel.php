<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\Consumer;

use GardenManager\Platform\Messaging\Tests\Fixture\OutboxTable;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * A service with only an inbox in platform_test and the consumer of the sample events, which make test-consumer runs:
 * the group of CONSUMER_GROUP, the broker of KAFKA_BROKERS, max.poll.interval.ms and session.timeout.ms of
 * CONSUMER_MAX_POLL_INTERVAL and CONSUMER_SESSION_TIMEOUT, the system connection as platform_system, short pauses
 * and a retention of one day pruned every second.
 */
final class ConsumerKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * Not test, whose logs stay in memory, unless a test of the package builds it.
     */
    public function __construct(string $environment = 'dev')
    {
        parent::__construct($environment, false);
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 3);
    }

    public function getCacheDir(): string
    {
        return sprintf('%s/gm-consumer-kernel/%s', sys_get_temp_dir(), $this->environment);
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir() . '/log';
    }

    private function getBundlesPath(): string
    {
        return dirname(__DIR__) . '/Relay/bundles.php';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->parameters()
            ->set('consumer.group', 'consumer-check')
            ->set('consumer.max_poll_interval', '300000')
            ->set('consumer.session_timeout', '45000');
        $container->extension('framework', ['secret' => 'platform-messaging', 'test' => 'test' === $this->environment]);
        $container->extension('doctrine', ['dbal' => ['url' => '%env(PLATFORM_TEST_DATABASE_URL)%']]);
        $container->extension('platform_persistence', ['system_connection' => ['url' => '%env(PLATFORM_TEST_SYSTEM_DATABASE_URL)%']]);
        $container->extension('platform_messaging', ['consumer' => [
            'brokers' => '%env(KAFKA_BROKERS)%',
            'group' => '%env(default:consumer.group:CONSUMER_GROUP)%',
            'topics' => [OutboxTable::TOPIC],
            'backoff' => 100,
            'max_backoff' => 1000,
            'poll_timeout' => 200,
            'metrics_interval' => 1000,
            'inbox' => ['retention' => 1, 'prune_interval' => 1000, 'prune_batch' => 2],
            'settings' => [
                'max.poll.interval.ms' => '%env(default:consumer.max_poll_interval:CONSUMER_MAX_POLL_INTERVAL)%',
                'session.timeout.ms' => '%env(default:consumer.session_timeout:CONSUMER_SESSION_TIMEOUT)%',
            ],
        ]]);
        $container->services()->set(SampleHandler::class)
            ->autoconfigure()
            ->args([service('platform_persistence.tenant_connection')]);
    }

    private function configureRoutes(RoutingConfigurator $routes): void {}
}
