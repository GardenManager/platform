<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use GardenManager\Platform\Api\Valkey\ValkeyConnection;
use GardenManager\Platform\Audit\Access\DenialLimit;
use GardenManager\Platform\Audit\Access\DenialMetrics;
use GardenManager\Platform\Audit\Access\DeniedAccessRecorder;
use GardenManager\Platform\Audit\AccessAuditEmitter;
use GardenManager\Platform\Audit\AuditEmitter;
use GardenManager\Platform\Audit\Doctrine\EntityAudit;
use GardenManager\Platform\Audit\Read\ReadRecorder;
use GardenManager\Platform\Audit\Tests\Fixture\Command\ChangeBedHandler;
use GardenManager\Platform\Audit\Tests\Fixture\Command\PlantBedHandler;
use GardenManager\Platform\Audit\Tests\Fixture\Command\RecordReadingHandler;
use GardenManager\Platform\Audit\Tests\Fixture\Command\RemoveBedHandler;
use GardenManager\Platform\Audit\Tests\Fixture\Read\BedsController;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Messaging\BestEffort\KafkaBestEffortPublisher;
use GardenManager\Platform\Messaging\Outbox\CommandScope;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * A service on platform_test, as platform_app, whose beds are audited, with the outbox of the service template and the
 * contracts of the repository, which the emitter checks every event against, and the Valkey of the integration tests,
 * which counts the denied requests.
 */
final class AuditKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    private const array PUBLIC = [
        CommandBus::class,
        TenantTransaction::class,
        TenantContext::class,
        AuditEmitter::class,
        EntityAudit::class,
        AccessAuditEmitter::class,
        CommandScope::class,
        CurrentPrincipal::class,
        DeniedAccessRecorder::class,
        DenialLimit::class,
        DenialMetrics::class,
        LoggerInterface::class,
        EntityManagerInterface::class,
        ManagerRegistry::class,
        ReadRecorder::class,
        KafkaBestEffortPublisher::class,
    ];

    public function __construct()
    {
        parent::__construct('test', false);
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir() . '/var/qa/kernel/audit';
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir() . '/log';
    }

    public function process(ContainerBuilder $container): void
    {
        foreach (self::PUBLIC as $id) {
            ($container->hasAlias($id) ? $container->getAlias($id) : $container->getDefinition($id))->setPublic(true);
        }
    }

    private function getBundlesPath(): string
    {
        return __DIR__ . '/bundles.php';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'platform-audit', 'test' => true]);
        $container->extension('platform_tenancy', ['membership_gate' => ['enabled' => false, 'reason' => 'The requests of the tests have no members.']]);
        // No broker answers there, so every standard read is dropped.
        $container->extension('platform_messaging', ['best_effort' => ['brokers' => '127.0.0.1:1']]);
        $container->extension('doctrine', [
            'dbal' => ['url' => '%env(PLATFORM_TEST_DATABASE_URL)%'],
            'orm' => [
                'naming_strategy' => 'doctrine.orm.naming_strategy.underscore_number_aware',
                'mappings' => ['Fixture' => [
                    'type' => 'attribute',
                    'is_bundle' => false,
                    'dir' => __DIR__ . '/Entity',
                    'prefix' => __NAMESPACE__ . '\Entity',
                ]],
            ],
        ]);

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set('Redis', ValkeyConnection::class)
            ->factory(ValkeyConnection::fromUrl(...))
            ->args(['%env(PLATFORM_TEST_VALKEY_URL)%']);
        $services->set(CurrentPrincipal::class, FixedPrincipal::class);
        $services->set(PermissionChecker::class, AllowingChecker::class);
        $services->set(PlantBedHandler::class);
        $services->set(ChangeBedHandler::class);
        $services->set(RemoveBedHandler::class);
        $services->set(RecordReadingHandler::class);
        $services->set(BedsController::class)->public()->tag('controller.service_arguments');
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        foreach (['list', 'show', 'stream', 'silent', 'standard', 'silentStandard', 'failing'] as $action) {
            $routes->add('beds_' . $action, '/v1/tenants/{tenantId}/beds/' . $action . ('show' === $action ? '/{bed}' : ''))
                ->controller([BedsController::class, $action])
                ->methods(['GET']);
        }
        $routes->add('nurseries', '/v1/nurseries')->controller([BedsController::class, 'nurseries'])->methods(['GET']);
        $routes->add('beds_outside', '/v1/beds')->controller([BedsController::class, 'outside'])->methods(['GET']);
    }
}
