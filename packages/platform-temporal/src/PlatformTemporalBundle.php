<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal;

use GardenManager\Platform\Messaging\Outbox\CommandScope;
use GardenManager\Platform\Messaging\Outbox\EventTrace;
use GardenManager\Platform\Messaging\Outbox\ServedUser;
use GardenManager\Platform\Messaging\Relay\AdvisoryLeaderLock;
use GardenManager\Platform\Persistence\System\SystemConnection;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Temporal\Activity\TenantStep;
use GardenManager\Platform\Temporal\Start\WorkflowStarts;
use GardenManager\Platform\Temporal\Starter\DbalStartRepository;
use GardenManager\Platform\Temporal\Starter\StarterMetrics;
use GardenManager\Platform\Temporal\Starter\StarterOptions;
use GardenManager\Platform\Temporal\Starter\StartRepository;
use GardenManager\Platform\Temporal\Starter\TemporalWorkflowService;
use GardenManager\Platform\Temporal\Starter\WorkflowService;
use GardenManager\Platform\Temporal\Starter\WorkflowStarter;
use GardenManager\Platform\Temporal\Starter\WorkflowStarterCommand;
use GardenManager\Platform\Temporal\Trace\ActivityTraceInterceptor;
use GardenManager\Platform\Tenancy\TenantContext;
use OpenTelemetry\API\Globals;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Workflows of a service: WorkflowStarts asks for one in the transaction of a command. With `starter`, the command
 * workflows:start-pending starts them at Temporal through the system connection of platform_persistence. The activities
 * of the worker run in the trace of the command that asked for their workflow.
 */
final class PlatformTemporalBundle extends AbstractBundle
{
    /**
     * The advisory lock of the starter, next to that of the outbox relay in the database of the service.
     */
    public const int LOCK_KEY = 1_965_118_258;

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('task_queue')->info('The task queue of the worker of this service, the name of the service')->isRequired()->cannotBeEmpty()->end()
                ->arrayNode('starter')
                    ->info('The starter, the command workflows:start-pending; it needs platform_persistence.system_connection and ext-grpc')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('address')->info('host:port of the gRPC API of Temporal')->isRequired()->cannotBeEmpty()->end()
                        ->scalarNode('namespace')->isRequired()->cannotBeEmpty()->end()
                        ->integerNode('timeout')->info('Milliseconds a start may take, connecting included')->defaultValue(2000)->min(1)->end()
                        ->integerNode('batch_size')->info('The starts read at once')->defaultValue(100)->min(1)->max(10000)->end()
                        ->integerNode('poll_interval')->info('Milliseconds between two polls that find nothing due')->defaultValue(250)->min(1)->end()
                        ->integerNode('lock_interval')->info('Milliseconds between two attempts of a follower to take the leader lock')->defaultValue(1000)->min(1)->end()
                        ->integerNode('retry_delay')->info('Milliseconds between two attempts while Temporal or the database is away')->defaultValue(1000)->min(1)->end()
                        ->integerNode('backoff')->info('Milliseconds a start waits after its first refusal, doubled after each further one')->defaultValue(1000)->min(1)->end()
                        ->integerNode('max_backoff')->info('The longest wait of a refused start, in milliseconds')->defaultValue(60000)->min(1)->end()
                        ->integerNode('metrics_interval')->info('Milliseconds between two exports of the metrics')->defaultValue(5000)->min(1)->end()
                    ->end()
                ->end()
            ->end();
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if ($builder->hasExtension('temporal')) {
            $builder->prependExtensionConfig('temporal', ['pool' => ['globalInterceptors' => [ActivityTraceInterceptor::class]]]);
        }
    }

    /** @param array<array-key, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $services->set(ActivityTraceInterceptor::class);
        $services->set(TenantStep::class)->args([
            service(TenantContext::class),
            service(TenantTransaction::class),
            service(ServedUser::class),
            service('logger'),
        ]);
        $services->set(WorkflowStarts::class)->args([
            service('platform_persistence.tenant_connection'),
            service(CommandScope::class),
            service(TenantContext::class),
            service(EventTrace::class),
            $config['task_queue'] ?? '',
        ]);

        $starter = $config['starter'] ?? [];
        if (!is_array($starter) || true !== ($starter['enabled'] ?? false)) {
            return;
        }
        $services->set(DbalStartRepository::class)->args([service(SystemConnection::class)]);
        $services->alias(StartRepository::class, DbalStartRepository::class);
        $services->set(TemporalWorkflowService::class)
            ->args([$starter['address'] ?? '', $starter['namespace'] ?? '', $starter['timeout'] ?? 2000, service('logger')])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->alias(WorkflowService::class, TemporalWorkflowService::class);
        $services->set('platform_temporal.leader_lock', AdvisoryLeaderLock::class)
            ->args([service(SystemConnection::class), self::LOCK_KEY])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->set(StarterMetrics::class)->args([inline_service()->factory([Globals::class, 'meterProvider'])]);
        $services->set(WorkflowStarter::class)
            ->args([
                service('platform_temporal.leader_lock'),
                service(StartRepository::class),
                service(WorkflowService::class),
                service(StarterMetrics::class),
                inline_service(NativeClock::class),
                service('logger'),
                inline_service(StarterOptions::class)->args([
                    '$batchSize' => $starter['batch_size'] ?? 100,
                    '$pollInterval' => $starter['poll_interval'] ?? 250,
                    '$lockInterval' => $starter['lock_interval'] ?? 1000,
                    '$retryDelay' => $starter['retry_delay'] ?? 1000,
                    '$backoff' => $starter['backoff'] ?? 1000,
                    '$maxBackoff' => $starter['max_backoff'] ?? 60000,
                    '$metricsInterval' => $starter['metrics_interval'] ?? 5000,
                ]),
            ])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->set(WorkflowStarterCommand::class)
            ->args([service(WorkflowStarter::class)])
            ->tag('console.command', ['command' => WorkflowStarterCommand::NAME, 'description' => WorkflowStarterCommand::DESCRIPTION]);
    }
}
