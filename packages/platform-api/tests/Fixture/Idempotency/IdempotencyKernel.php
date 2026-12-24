<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture\Idempotency;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Api\Idempotency\KeyOwner;
use GardenManager\Platform\Api\Tests\Fixture\Concurrency\CarelessPlantController;
use GardenManager\Platform\Api\Tests\Fixture\Concurrency\ChangePlantController;
use GardenManager\Platform\Api\Tests\Fixture\RecordingLogger;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * A kernel with idempotency keys on platform_test: POST /plants and /other-plants need them, as do /streamed-plants
 * and /binary-plants, whose answers cannot be recorded; POST /plants-without-keys is exempt, and POST /unprotected needs
 * them without a transaction. PATCH /plants compares the version 3 with its If-Match, and PATCH /careless-plants
 * compares nothing. The X-Principal header names the principal of a request, the clock is a MockClock and the logger records.
 */
final class IdempotencyKernel extends Kernel
{
    use MicroKernelTrait;

    public const int RETENTION = 3600;
    public const int LOCK_TIMEOUT = 200;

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
        $container->extension('platform_api', [
            'routes_without_idempotency_key' => ['plants_without_keys' => 'Its repetition is part of the tests.'],
            'route_audit' => ['not_audited_routes' => array_fill_keys(
                ['plants', 'other_plants', 'streamed_plants', 'binary_plants', 'plants_without_keys', 'change_plant', 'change_careless_plant', 'unprotected'],
                'A probe of the tests.',
            )],
            'idempotency' => ['connection' => 'test.connection', 'retention' => self::RETENTION, 'lock_timeout' => self::LOCK_TIMEOUT, 'system_connection' => 'test.connection'],
        ]);

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set(RecordingLogger::class);
        $services->alias('logger', RecordingLogger::class);
        $services->set('test.connection', Connection::class)->factory(IdempotencyDatabase::app(...))->public();
        $services->alias(Connection::class, 'test.connection');
        $services->set('clock', MockClock::class)->public();
        $services->set(HeaderPrincipal::class);
        $services->alias(KeyOwner::class, HeaderPrincipal::class);
        $services->set(RequestTransaction::class)
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'begin', 'priority' => 6])
            ->tag('kernel.event_listener', ['event' => 'kernel.response', 'method' => 'commit', 'priority' => -2048])
            ->tag('kernel.event_listener', ['event' => 'kernel.exception', 'method' => 'rollBack', 'priority' => 2048]);
        foreach ([CreatePlantController::class, ChangePlantController::class, CarelessPlantController::class] as $controller) {
            $services->set($controller)->public()->tag('controller.service_arguments');
        }
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('plants', '/plants')->methods(['POST'])->controller(CreatePlantController::class);
        $routes->add('other_plants', '/other-plants')->methods(['POST'])->controller(CreatePlantController::class);
        $routes->add('streamed_plants', '/streamed-plants')->methods(['POST'])->controller(CreatePlantController::class)->defaults(['answer' => 'streamed']);
        $routes->add('binary_plants', '/binary-plants')->methods(['POST'])->controller(CreatePlantController::class)->defaults(['answer' => 'binary']);
        $routes->add('plants_without_keys', '/plants-without-keys')->methods(['POST'])->controller(CreatePlantController::class);
        $routes->add('change_plant', '/plants')->methods(['PATCH'])->controller(ChangePlantController::class);
        $routes->add('change_careless_plant', '/careless-plants')->methods(['PATCH'])->controller(CarelessPlantController::class);
        $routes->add('unprotected', '/unprotected')->methods(['POST'])->controller(CreatePlantController::class);
    }
}
