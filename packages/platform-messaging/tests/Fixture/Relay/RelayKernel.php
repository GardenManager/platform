<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\Relay;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use GardenManager\Platform\Cqrs\PlatformCqrsBundle;
use GardenManager\Platform\Messaging\PlatformMessagingBundle;
use GardenManager\Platform\Messaging\Relay\DbalOutboxRepository;
use GardenManager\Platform\Observability\PlatformObservabilityBundle;
use GardenManager\Platform\Persistence\PlatformPersistenceBundle;
use GardenManager\Platform\Tenancy\PlatformTenancyBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * A service with only an outbox in platform_test and its relay, which make test-relay runs: the system connection
 * as platform_system, the broker of KAFKA_BROKERS and short intervals. With $killBeforeMark the relay kills its own
 * process when it is about to mark what the broker confirmed.
 */
final class RelayKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly bool $killBeforeMark = false)
    {
        // Not test, whose logs stay in memory.
        parent::__construct('dev', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new MonologBundle();
        yield new DoctrineBundle();
        yield new PlatformObservabilityBundle();
        yield new PlatformTenancyBundle();
        yield new PlatformPersistenceBundle();
        yield new PlatformCqrsBundle();
        yield new PlatformMessagingBundle();
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 3);
    }

    public function getCacheDir(): string
    {
        return sprintf('%s/gm-relay-kernel/%s', sys_get_temp_dir(), $this->killBeforeMark ? 'kill-before-mark' : 'relay');
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir() . '/log';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'platform-messaging']);
        $container->extension('doctrine', ['dbal' => ['url' => '%env(PLATFORM_TEST_DATABASE_URL)%']]);
        $container->extension('platform_persistence', ['system_connection' => ['url' => '%env(PLATFORM_TEST_SYSTEM_DATABASE_URL)%']]);
        $container->extension('platform_messaging', ['relay' => [
            'brokers' => '%env(KAFKA_BROKERS)%',
            'batch_size' => 50,
            'poll_interval' => 100,
            'lock_interval' => 500,
            'shutdown_timeout' => 5000,
            'metrics_interval' => 1000,
        ]]);
        if ($this->killBeforeMark) {
            $container->services()->set(KillBeforeMark::class)
                ->decorate(DbalOutboxRepository::class)
                ->args([service('.inner')]);
        }
    }

    private function configureRoutes(RoutingConfigurator $routes): void {}
}
