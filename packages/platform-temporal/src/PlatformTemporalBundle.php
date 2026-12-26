<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal;

use GardenManager\Platform\Messaging\Outbox\CommandScope;
use GardenManager\Platform\Messaging\Outbox\EventTrace;
use GardenManager\Platform\Messaging\Outbox\ServedUser;
use GardenManager\Platform\Messaging\Relay\AdvisoryLeaderLock;
use GardenManager\Platform\Observability\Log\TenantIdSource;
use GardenManager\Platform\Observability\Trace\TraceContext;
use GardenManager\Platform\Persistence\System\SystemConnection;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Temporal\Activity\ActivityFailureInterceptor;
use GardenManager\Platform\Temporal\Activity\CellStep;
use GardenManager\Platform\Temporal\Activity\ExecutionRecords;
use GardenManager\Platform\Temporal\Activity\ExpiredExecutions;
use GardenManager\Platform\Temporal\Activity\PurgeExecutionsCommand;
use GardenManager\Platform\Temporal\Activity\TenantStep;
use GardenManager\Platform\Temporal\Metrics\ReportedMetrics;
use GardenManager\Platform\Temporal\Start\WorkflowStarts;
use GardenManager\Platform\Temporal\Starter\ClientCertificate;
use GardenManager\Platform\Temporal\Starter\DbalStartRepository;
use GardenManager\Platform\Temporal\Starter\StarterMetrics;
use GardenManager\Platform\Temporal\Starter\StarterOptions;
use GardenManager\Platform\Temporal\Starter\StartRepository;
use GardenManager\Platform\Temporal\Starter\TemporalWorkflowService;
use GardenManager\Platform\Temporal\Starter\WorkflowService;
use GardenManager\Platform\Temporal\Starter\WorkflowStarter;
use GardenManager\Platform\Temporal\Starter\WorkflowStarterCommand;
use GardenManager\Platform\Temporal\Trace\ActivityTraceInterceptor;
use GardenManager\Platform\Temporal\Trace\TracedWorkerFactory;
use GardenManager\Platform\Temporal\Trace\WorkflowMetrics;
use GardenManager\Platform\Temporal\Trace\WorkflowRuns;
use GardenManager\Platform\Temporal\Trace\WorkflowTenantId;
use GardenManager\Platform\Temporal\Trace\WorkflowTraceContext;
use GardenManager\Platform\Temporal\Trace\WorkflowTraceInterceptor;
use GardenManager\Platform\Tenancy\TenantContext;
use OpenTelemetry\API\Globals;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * Workflows of a service: WorkflowStarts asks for one in the transaction of a command. With `starter`, the command
 * workflows:start-pending starts them at Temporal through the system connection of platform_persistence. The workflows
 * and activities of the worker run in the trace of the command that asked for them, their failures reach the history
 * without their messages, and the worker exports its telemetry after each task. The activities that run through
 * TenantStep are recorded in the table activity_execution, which the command activities:purge clears of old records
 * through the system connection.
 */
final class PlatformTemporalBundle extends AbstractBundle
{
    /**
     * The advisory lock of the starter, next to that of the outbox relay in the database of the service.
     */
    public const int LOCK_KEY = 1_965_118_258;

    /** The tag of the ReportedMetrics, which autoconfiguration adds. */
    public const string METRICS_TAG = 'platform_temporal.reported_metrics';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('task_queue')->info('The task queue of the worker of this service, the name of the service')->isRequired()->cannotBeEmpty()->end()
                ->integerNode('execution_retention')->info('The days a recorded activity is kept')->defaultValue(30)->min(1)->end()
                ->arrayNode('starter')
                    ->info('The starter, the command workflows:start-pending; it needs platform_persistence.system_connection and ext-grpc')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('address')->info('host:port of the gRPC API of Temporal')->isRequired()->cannotBeEmpty()->end()
                        ->scalarNode('namespace')->isRequired()->cannotBeEmpty()->end()
                        ->arrayNode('tls')
                            ->info('Mutual TLS, with files in PEM; without any of them the connection has no TLS')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('ca')->info('The CA of the server')->defaultValue('')->end()
                                ->scalarNode('certificate')->info('The certificate of the starter')->defaultValue('')->end()
                                ->scalarNode('key')->info('The private key of that certificate')->defaultValue('')->end()
                            ->end()
                        ->end()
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
            $builder->prependExtensionConfig('temporal', ['pool' => [
                'workerFactory' => TracedWorkerFactory::class,
                'globalInterceptors' => [ActivityTraceInterceptor::class, ActivityFailureInterceptor::class, WorkflowTraceInterceptor::class],
            ]]);
        }
    }

    /** @param array<array-key, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->registerForAutoconfiguration(ReportedMetrics::class)->addTag(self::METRICS_TAG);
        $services = $container->services();
        $services->set(ActivityTraceInterceptor::class)->args([service(WorkflowMetrics::class)]);
        $services->set(WorkflowRuns::class);
        $services->set(WorkflowMetrics::class)->args([inline_service()->factory([Globals::class, 'meterProvider'])]);
        $services->set(WorkflowTraceInterceptor::class)->args([service(WorkflowRuns::class), service(WorkflowMetrics::class)]);
        $services->set(WorkflowTraceContext::class)
            ->decorate(TraceContext::class, invalidBehavior: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
            ->args([service('.inner'), service(WorkflowRuns::class)]);
        $services->set(WorkflowTenantId::class)
            ->decorate(TenantIdSource::class, invalidBehavior: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
            ->args([service('.inner'), service(WorkflowRuns::class)]);
        $services->set(ActivityFailureInterceptor::class)->args([service('logger')]);
        $services->set(ExecutionRecords::class)->args([
            service('platform_persistence.tenant_connection'),
            service('temporal.data_converter'),
            service('clock'),
            service('logger'),
        ]);
        $services->set(TenantStep::class)->args([
            service(TenantContext::class),
            service(TenantTransaction::class),
            service(ServedUser::class),
            service(ExecutionRecords::class),
        ]);
        $services->set(CellStep::class)->args([service(TenantContext::class), service(TenantTransaction::class), service(ServedUser::class)]);
        $services->set(ExpiredExecutions::class)->args([service(SystemConnection::class), service('clock'), $config['execution_retention'] ?? 30]);
        $services->set(PurgeExecutionsCommand::class)
            ->args([service(ExpiredExecutions::class), service('logger')])
            ->tag('console.command', ['command' => PurgeExecutionsCommand::NAME, 'description' => PurgeExecutionsCommand::DESCRIPTION]);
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
        $tls = is_array($starter['tls'] ?? null) ? $starter['tls'] : [];
        $services->set(TemporalWorkflowService::class)
            ->args([
                $starter['address'] ?? '',
                $starter['namespace'] ?? '',
                $starter['timeout'] ?? 2000,
                service('logger'),
                inline_service(ClientCertificate::class)
                    ->factory([ClientCertificate::class, 'fromFiles'])
                    ->args([$tls['ca'] ?? '', $tls['certificate'] ?? '', $tls['key'] ?? '']),
            ])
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
                tagged_iterator(self::METRICS_TAG),
            ])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->set(WorkflowStarterCommand::class)
            ->args([service(WorkflowStarter::class)])
            ->tag('console.command', ['command' => WorkflowStarterCommand::NAME, 'description' => WorkflowStarterCommand::DESCRIPTION]);
    }
}
