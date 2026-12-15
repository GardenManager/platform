<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging;

use GardenManager\Platform\Messaging\Outbox\CommandScope;
use GardenManager\Platform\Messaging\Outbox\EventTopics;
use GardenManager\Platform\Messaging\Outbox\EventTrace;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use GardenManager\Platform\Messaging\Outbox\RepresentedUser;
use GardenManager\Platform\Messaging\Relay\AdvisoryLeaderLock;
use GardenManager\Platform\Messaging\Relay\DbalOutboxRepository;
use GardenManager\Platform\Messaging\Relay\KafkaPublisher;
use GardenManager\Platform\Messaging\Relay\LeaderLock;
use GardenManager\Platform\Messaging\Relay\OutboxRelayCommand;
use GardenManager\Platform\Messaging\Relay\OutboxRepository;
use GardenManager\Platform\Messaging\Relay\Publisher;
use GardenManager\Platform\Messaging\Relay\Relay;
use GardenManager\Platform\Messaging\Relay\RelayMetrics;
use GardenManager\Platform\Messaging\Relay\RelayOptions;
use GardenManager\Platform\Persistence\System\SystemConnection;
use GardenManager\Platform\Tenancy\TenantContext;
use LogicException;
use OpenTelemetry\API\Globals;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The transactional outbox: OutboxEmitter writes the events of a command, with the topic that the AsyncAPI catalog
 * in `contracts` gives their type. With `relay`, the command outbox:relay publishes them to Kafka through the system
 * connection of platform_persistence.
 */
final class PlatformMessagingBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('contracts')
                    ->info('The directory of the event contracts, whose asyncapi.json maps each event type to its topic; read when the container is built')
                    ->defaultValue('%kernel.project_dir%/../../contracts/events')
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('relay')
                    ->info('The outbox relay, the command outbox:relay; it needs platform_persistence.system_connection')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('brokers')->info('bootstrap.servers of librdkafka')->isRequired()->cannotBeEmpty()->end()
                        ->integerNode('batch_size')->info('The rows read and sent at once, at most 10000')->defaultValue(500)->min(1)->max(10000)->end()
                        ->integerNode('poll_interval')->info('Milliseconds between two polls of an empty outbox')->defaultValue(250)->min(1)->end()
                        ->integerNode('lock_interval')->info('Milliseconds between two attempts of a follower to take the leader lock')->defaultValue(1000)->min(1)->end()
                        ->integerNode('shutdown_timeout')->info('Milliseconds a stopping relay waits for the broker to confirm what it sent')->defaultValue(10000)->min(1)->end()
                        ->integerNode('metrics_interval')->info('Milliseconds between two exports of the metrics')->defaultValue(5000)->min(1)->end()
                        ->arrayNode('producer')
                            ->info('More librdkafka settings, such as security.protocol; the settings the relay depends on cannot be changed')
                            ->useAttributeAsKey('name')
                            ->normalizeKeys(false)
                            ->scalarPrototype()->end()
                            ->validate()
                                ->ifTrue(static fn(array $settings): bool => [] !== array_intersect_key($settings, KafkaPublisher::SETTINGS + KafkaPublisher::RESERVED))
                                ->thenInvalid('The relay sets %s itself.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /** @param array<array-key, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $contracts = is_string($config['contracts'] ?? null) ? $config['contracts'] : '';
        $directory = $builder->getParameterBag()->resolveValue($contracts);
        if (!is_string($directory)) {
            throw new LogicException('platform_messaging.contracts must be a path.');
        }
        $topics = EventTopics::read($directory);
        $builder->addResource(new FileResource($directory . '/asyncapi.json'));

        $services = $container->services();
        $connection = service('platform_persistence.tenant_connection');
        $services->set(CommandScope::class)
            ->args([$connection])
            ->tag('messenger.middleware', ['bus' => 'command.bus', 'after' => 'doctrine_transaction'])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->set(EventTrace::class)->args([service('request_stack')]);
        $services->set(EventTopics::class)->args([$topics]);
        $services->set(OutboxEmitter::class)->args([
            $connection,
            service(CommandScope::class),
            service(TenantContext::class),
            service(EventTrace::class),
            service(EventTopics::class),
            service(RepresentedUser::class)->nullOnInvalid(),
            'test' === $builder->getParameter('kernel.environment') ? $contracts : null,
        ]);

        $relay = $config['relay'] ?? [];
        if (is_array($relay) && true === ($relay['enabled'] ?? false)) {
            $this->loadRelay($relay, $container);
        }
    }

    /** @param array<array-key, mixed> $relay */
    private function loadRelay(array $relay, ContainerConfigurator $container): void
    {
        $producer = is_array($relay['producer'] ?? null) ? $relay['producer'] : [];
        $services = $container->services();
        $services->set(DbalOutboxRepository::class)->args([service(SystemConnection::class)]);
        $services->alias(OutboxRepository::class, DbalOutboxRepository::class);
        $services->set(AdvisoryLeaderLock::class)
            ->args([service(SystemConnection::class)])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->alias(LeaderLock::class, AdvisoryLeaderLock::class);
        $services->set(KafkaPublisher::class)
            ->args([['bootstrap.servers' => $relay['brokers'] ?? ''] + $producer, service('logger')])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->alias(Publisher::class, KafkaPublisher::class);
        $services->set(RelayMetrics::class)->args([inline_service()->factory([Globals::class, 'meterProvider'])]);
        $services->set(Relay::class)
            ->args([
                service(LeaderLock::class),
                service(OutboxRepository::class),
                service(Publisher::class),
                service(RelayMetrics::class),
                inline_service(NativeClock::class),
                service('logger'),
                inline_service(RelayOptions::class)->args([
                    '$batchSize' => $relay['batch_size'] ?? 500,
                    '$pollInterval' => $relay['poll_interval'] ?? 250,
                    '$lockInterval' => $relay['lock_interval'] ?? 1000,
                    '$shutdownTimeout' => $relay['shutdown_timeout'] ?? 10000,
                    '$metricsInterval' => $relay['metrics_interval'] ?? 5000,
                ]),
            ])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->set(OutboxRelayCommand::class)
            ->args([service(Relay::class)])
            ->tag('console.command', ['command' => OutboxRelayCommand::NAME, 'description' => OutboxRelayCommand::DESCRIPTION]);
    }
}
