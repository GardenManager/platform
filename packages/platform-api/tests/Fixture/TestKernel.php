<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture;

use DomainException;
use GardenManager\Platform\Api\Health\HealthRouteLoader;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * A kernel with the bundles of bundles.php, the health routes, /throw/{kind}, two readiness checks
 * and DomainException mapped to 409.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(string $environment, bool $debug)
    {
        parent::__construct($environment, $debug);
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return sprintf('%s/var/qa/kernel/%s-%d', $this->getProjectDir(), $this->environment, (int) $this->debug);
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir() . '/log';
    }

    private function getBundlesPath(): string
    {
        return __DIR__ . '/bundles.php';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'platform-api', 'test' => true]);
        $container->extension('platform_api', [
            'exception_status' => [DomainException::class => 409],
            'route_audit' => ['not_audited_routes' => ['throw' => 'A probe of the tests.']],
        ]);

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set(RecordingLogger::class)->public();
        $services->alias('logger', RecordingLogger::class);
        $services->set(ThrowingController::class)->public()->tag('controller.service_arguments');
        $services->set('check.database', StaticCheck::class)->args(['database']);
        $services->set('check.redis', StaticCheck::class)->args(['redis'])->public();
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', HealthRouteLoader::TYPE);
        $routes->add('throw', '/throw/{kind}')->controller(ThrowingController::class);
        $routes->add('unclassified', '/unclassified')->controller(ThrowingController::class);
    }
}
