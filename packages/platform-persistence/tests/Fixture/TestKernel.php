<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture;

use GardenManager\Platform\Observability\Log\PrincipalIdSource;
use GardenManager\Platform\Persistence\Http\WritableReads;
use GardenManager\Platform\Persistence\PlatformPersistenceBundle;
use GardenManager\Platform\Persistence\System\SystemConnection;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\Status\TenantStatuses;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * A kernel with the probe routes on platform_test, reached as platform_app through PLATFORM_TEST_DATABASE_URL, the
 * system connection as platform_system when $system is set, and the services of $services with their tags.
 */
final class TestKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    public const string TENANT_LESS_ROUTE = 'settings_tenant_less';
    public const string OUTSIDE_COMMAND = 'probe:outside';
    public const string GUARDED_COMMAND = 'probe:guarded';

    private const array PUBLIC = [
        TenantTransaction::class, TenantContext::class, PlatformPersistenceBundle::TRANSACTION_GUARD, SystemConnection::class,
        RecordingLogger::class, ExceptionRecorder::class, TransactionStatuses::class,
    ];

    /**
     * @param array<class-string, array<string, array<string, mixed>>> $services the tags of each fixture service by name
     */
    public function __construct(
        private readonly array $services = [],
        private readonly bool $system = false,
    ) {
        parent::__construct('test', false);
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return sprintf('%s/var/qa/kernel/%s', $this->getProjectDir(), hash('xxh128', serialize([$this->services, $this->system])));
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir() . '/log';
    }

    public function process(ContainerBuilder $container): void
    {
        foreach (self::PUBLIC as $id) {
            if ($container->hasDefinition($id)) {
                $container->getDefinition($id)->setPublic(true);
            }
        }
    }

    private function getBundlesPath(): string
    {
        return __DIR__ . '/bundles.php';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'platform-persistence', 'test' => true]);
        $container->extension('doctrine', [
            'dbal' => ['url' => '%env(PLATFORM_TEST_DATABASE_URL)%'],
            'orm' => ['mappings' => ['Probe' => [
                'type' => 'attribute',
                'is_bundle' => false,
                'dir' => __DIR__ . '/Entity',
                'prefix' => __NAMESPACE__ . '\Entity',
            ]]],
        ]);
        $container->extension('platform_tenancy', [
            'tenant_less_routes' => [
                self::TENANT_LESS_ROUTE => 'The probe of a tenant-less route.',
                'live' => 'The probe of a liveness check.',
                'live_settings' => 'The probe of a statement without a transaction.',
            ],
            'membership_gate' => ['enabled' => false, 'reason' => 'The probes authenticate no principal.'],
        ]);
        $persistence = [
            'routes_without_transaction' => [
                'live' => 'The probe of a liveness check.',
                'live_settings' => 'The probe of a statement without a transaction.',
            ],
            'commands_outside_transaction' => [self::OUTSIDE_COMMAND => 'The probe of a listed command.'],
        ];
        if ($this->system) {
            $persistence['system_connection'] = ['url' => '%env(PLATFORM_TEST_SYSTEM_DATABASE_URL)%'];
        }
        $container->extension('platform_persistence', $persistence);

        $services = $container->services()->defaults()->autowire();
        $services->set(RecordingLogger::class);
        $services->set(WritableReads::class, WritableSettings::class);
        $services->set(TransactionStatuses::class)->arg('$connection', service('doctrine.dbal.default_connection'));
        $services->alias(TenantStatuses::class, TransactionStatuses::class);
        $services->set(HeaderPrincipalId::class);
        $services->alias(PrincipalIdSource::class, HeaderPrincipalId::class);
        $services->alias('logger', RecordingLogger::class);
        $services->set(ExceptionRecorder::class)->tag('kernel.event_listener', ['event' => 'kernel.exception', 'priority' => 4096]);
        $services->set(BeginAfterResponse::class)->tag('kernel.event_listener', ['event' => 'kernel.response', 'priority' => BeginAfterResponse::PRIORITY]);
        $services->set(ProbeController::class)->public()->tag('controller.service_arguments');
        $services->set('probe.outside', ProbeCommand::class)->tag('console.command', ['command' => self::OUTSIDE_COMMAND]);
        $services->set('probe.guarded', ProbeCommand::class)->tag('console.command', ['command' => self::GUARDED_COMMAND]);
        foreach ($this->services as $class => $tags) {
            $service = $services->set($class);
            foreach ($tags as $name => $attributes) {
                $service->tag($name, $attributes);
            }
        }
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $tenant = '/v1/tenants/{tenantId}';
        $routes->add('settings', $tenant . '/settings')->controller([ProbeController::class, 'settings']);
        $routes->add(self::TENANT_LESS_ROUTE, '/v1/settings')->controller([ProbeController::class, 'settings']);
        $routes->add(WritableSettings::ROUTE, $tenant . '/writable-settings')->controller([ProbeController::class, 'settings']);
        $routes->add('write', $tenant . '/write')->controller([ProbeController::class, 'write']);
        $routes->add('fail', $tenant . '/fail')->controller([ProbeController::class, 'writeThenFail']);
        $routes->add('leave_open', $tenant . '/leave-open')->controller([ProbeController::class, 'writeAndLeaveOpen']);
        $routes->add('persist', $tenant . '/persist')->controller([ProbeController::class, 'persist']);
        $routes->add('swallow', $tenant . '/swallow')->controller([ProbeController::class, 'swallowFailure']);
        $routes->add('swallow_in_savepoint', $tenant . '/swallow-in-savepoint')->controller([ProbeController::class, 'swallowFailureInSavepoint']);
        $routes->add('fail_at_commit', $tenant . '/fail-at-commit')->controller([ProbeController::class, 'failAtCommit']);
        $routes->add(BeginAfterResponse::ROUTE, $tenant . '/begin-after-response')->controller([ProbeController::class, 'live']);
        $routes->add('entity_manager', $tenant . '/entity-manager')->controller([ProbeController::class, 'entityManager']);
        $routes->add('live', '/live')->controller([ProbeController::class, 'live']);
        $routes->add('live_settings', '/live/settings')->controller([ProbeController::class, 'settings']);
    }
}
