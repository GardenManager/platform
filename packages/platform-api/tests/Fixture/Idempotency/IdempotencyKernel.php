<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture\Idempotency;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use GardenManager\Platform\Api\Tests\Fixture\RecordingLogger;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * A kernel with idempotency keys on platform_test: POST /plants and /other-plants take them, as do /streamed-plants
 * and /binary-plants, whose answers cannot be recorded; POST /plants-without-keys does not, and POST /unprotected takes
 * them without a transaction. The X-Principal header authenticates a request, the clock is a
 * MockClock and the logger records.
 */
final class IdempotencyKernel extends Kernel
{
    use MicroKernelTrait;

    public const int RETENTION = 3600;

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 3);
    }

    public function getCacheDir(): string
    {
        return sprintf('%s/var/qa/kernel/idempotency-%s', $this->getProjectDir(), $this->environment);
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir() . '/log';
    }

    private function getBundlesPath(): string
    {
        return dirname(__DIR__) . '/bundles.php';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'platform-api', 'test' => true]);
        $container->extension('platform_api', ['idempotency' => ['connection' => 'test.connection', 'retention' => self::RETENTION]]);

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set(RecordingLogger::class);
        $services->alias('logger', RecordingLogger::class);
        $services->set('test.connection', Connection::class)->factory(IdempotencyDatabase::app(...))->public();
        $services->alias(Connection::class, 'test.connection');
        $services->set('clock', MockClock::class)->public();
        $services->set('security.untracked_token_storage', TokenStorage::class);
        $services->set(HeaderPrincipal::class)
            ->args([service('security.untracked_token_storage')])
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'priority' => 8]);
        $services->set(RequestTransaction::class)
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'begin', 'priority' => 6])
            ->tag('kernel.event_listener', ['event' => 'kernel.response', 'method' => 'commit', 'priority' => -2048])
            ->tag('kernel.event_listener', ['event' => 'kernel.exception', 'method' => 'rollBack', 'priority' => 2048]);
        $services->set(CreatePlantController::class)->public()->tag('controller.service_arguments');
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('plants', '/plants')->methods(['POST'])->controller(CreatePlantController::class)->defaults([IdempotencyKeys::ROUTE_DEFAULT => true]);
        $routes->add('other_plants', '/other-plants')->methods(['POST'])->controller(CreatePlantController::class)->defaults([IdempotencyKeys::ROUTE_DEFAULT => true]);
        $routes->add('streamed_plants', '/streamed-plants')->methods(['POST'])->controller(CreatePlantController::class)->defaults([IdempotencyKeys::ROUTE_DEFAULT => true, 'answer' => 'streamed']);
        $routes->add('binary_plants', '/binary-plants')->methods(['POST'])->controller(CreatePlantController::class)->defaults([IdempotencyKeys::ROUTE_DEFAULT => true, 'answer' => 'binary']);
        $routes->add('plants_without_keys', '/plants-without-keys')->methods(['POST'])->controller(CreatePlantController::class);
        $routes->add('unprotected', '/unprotected')->methods(['POST'])->controller(CreatePlantController::class)->defaults([IdempotencyKeys::ROUTE_DEFAULT => true]);
    }
}
