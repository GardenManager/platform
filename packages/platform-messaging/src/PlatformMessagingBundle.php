<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging;

use GardenManager\Platform\Messaging\BestEffort\BestEffortPublisher;
use GardenManager\Platform\Messaging\BestEffort\KafkaBestEffortPublisher;
use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumeCommand;
use GardenManager\Platform\Messaging\Consumer\ConsumedEventUser;
use GardenManager\Platform\Messaging\Consumer\Consumer;
use GardenManager\Platform\Messaging\Consumer\ConsumerMetrics;
use GardenManager\Platform\Messaging\Consumer\ConsumerOptions;
use GardenManager\Platform\Messaging\Consumer\DbalInboxRepository;
use GardenManager\Platform\Messaging\Consumer\DbalInboxRetentionRepository;
use GardenManager\Platform\Messaging\Consumer\DeadLetters;
use GardenManager\Platform\Messaging\Consumer\EventDecoder;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\Consumer\EventProcessor;
use GardenManager\Platform\Messaging\Consumer\EventSource;
use GardenManager\Platform\Messaging\Consumer\InboxRepository;
use GardenManager\Platform\Messaging\Consumer\InboxRetentionRepository;
use GardenManager\Platform\Messaging\Consumer\KafkaDeadLetters;
use GardenManager\Platform\Messaging\Consumer\KafkaEventSource;
use GardenManager\Platform\Messaging\Consumer\TenantEventProcessor;
use GardenManager\Platform\Messaging\DeadLetter\DeadLetterReplay;
use GardenManager\Platform\Messaging\DeadLetter\DeadLetterStream;
use GardenManager\Platform\Messaging\DeadLetter\KafkaDeadLetterStream;
use GardenManager\Platform\Messaging\DeadLetter\KafkaReplayPublisher;
use GardenManager\Platform\Messaging\DeadLetter\ReplayMetrics;
use GardenManager\Platform\Messaging\DeadLetter\ReplayOptions;
use GardenManager\Platform\Messaging\DeadLetter\ReplayPublisher;
use GardenManager\Platform\Messaging\DependencyInjection\EventHandlerPass;
use GardenManager\Platform\Messaging\Kafka\KafkaLog;
use GardenManager\Platform\Messaging\Outbox\CommandScope;
use GardenManager\Platform\Messaging\Outbox\EventEncoder;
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
use GardenManager\Platform\Messaging\Secret\SecretOpener;
use GardenManager\Platform\Messaging\Secret\SecretSealer;
use GardenManager\Platform\Persistence\System\SystemConnection;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use LogicException;
use OpenTelemetry\API\Globals;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_locator;

/**
 * The transactional outbox: OutboxEmitter writes the events of a command, with the topic that the AsyncAPI catalog
 * in `contracts` gives their type. With `relay`, the command outbox:relay publishes them to Kafka through the system
 * connection of platform_persistence. With `consumer`, the command events:consume runs the handler of each event of
 * its topics, which #[AsEventHandler] registers, once per event through the inbox. With `replay`, DeadLetterReplay sends
 * the dead letters of the consumer that a DeadLetterSelector of the service picks back to their topic. With `secrets`,
 * SecretSealer seals the secrets of a command and SecretOpener opens them in the service that carries it out.
 */
final class PlatformMessagingBundle extends AbstractBundle
{
    private const int MAX_EVENT_BYTES_CEILING = 983040;

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('contracts')
                    ->info('The directory of the event contracts, whose asyncapi.json maps each event type to its topic; read when the container is built')
                    ->defaultValue('%kernel.project_dir%/../../contracts/events')
                    ->cannotBeEmpty()
                ->end()
                ->integerNode('max_event_bytes')
                    ->info('The largest event, in bytes of its JSON, that OutboxEmitter stores; a larger one fails its command with the 422 problem event-too-large. The relay sets message.max.bytes of its producer from it. Lower it only while no unpublished event is larger')
                    ->defaultValue(OutboxEmitter::DEFAULT_MAX_EVENT_BYTES)
                    ->min(1024)
                    ->max(self::MAX_EVENT_BYTES_CEILING)
                ->end()
                ->arrayNode('secrets')
                    ->info('The keys of the secrets that commands carry, X25519 keys of 32 bytes in base64: a service that asks for a command seals them, and only the service that carries it out opens them')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('public_key')->info('The public key of the service that carries the commands out, for SecretSealer')->defaultNull()->end()
                        ->scalarNode('private_key')->info('The private key of this service, for SecretOpener')->defaultNull()->end()
                    ->end()
                ->end()
                ->append($this->consumer())
                ->arrayNode('replay')
                    ->info('The replay of the dead letters of the consumer, DeadLetterReplay, which reads the dead-letter topics of its topics with the brokers and settings of the consumer, in a group of its own')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('group')->info('The consumer group of the replay, <service>.<name>, another than that of the consumer')->isRequired()->cannotBeEmpty()->end()
                        ->integerNode('timeout')->info('Milliseconds the replay waits for the next dead letter or the end of a partition before it fails')->defaultValue(30000)->min(1)->end()
                    ->end()
                ->end()
                ->arrayNode('best_effort')
                    ->info('BestEffortPublisher, which sends an event to Kafka without the outbox and gives it up when the broker does not confirm it in time')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('brokers')->info('bootstrap.servers of librdkafka')->isRequired()->cannotBeEmpty()->end()
                        ->integerNode('flush_timeout')->info('Milliseconds the publisher waits for the broker to confirm an event')->defaultValue(KafkaBestEffortPublisher::DEFAULT_FLUSH_TIMEOUT)->min(1)->end()
                        ->arrayNode('producer')
                            ->info('More librdkafka settings, such as security.protocol; the settings the publisher depends on cannot be changed')
                            ->useAttributeAsKey('name')
                            ->normalizeKeys(false)
                            ->scalarPrototype()->end()
                            ->validate()
                                ->ifTrue(static fn(array $settings): bool => [] !== array_intersect_key($settings, KafkaBestEffortPublisher::SETTINGS + KafkaPublisher::RESERVED))
                                ->thenInvalid('The best-effort publisher sets %s itself.')
                            ->end()
                        ->end()
                    ->end()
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

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new EventHandlerPass());
    }

    /** @param array<array-key, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $contracts = is_string($config['contracts'] ?? null) ? $config['contracts'] : '';
        $maxEventBytes = is_int($config['max_event_bytes'] ?? null) ? $config['max_event_bytes'] : OutboxEmitter::DEFAULT_MAX_EVENT_BYTES;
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
        $services->set(EventEncoder::class)->args([
            service(EventTrace::class),
            service(EventTopics::class),
            $maxEventBytes,
            service(RepresentedUser::class)->nullOnInvalid(),
            'test' === $builder->getParameter('kernel.environment') ? $contracts : null,
        ]);
        $services->set(OutboxEmitter::class)->args([
            $connection,
            service(CommandScope::class),
            service(TenantContext::class),
            service(EventEncoder::class),
        ]);
        $bestEffort = $config['best_effort'] ?? [];
        if (is_array($bestEffort) && true === ($bestEffort['enabled'] ?? false)) {
            $this->loadBestEffort($bestEffort, $maxEventBytes, $container);
        }

        $builder->registerAttributeForAutoconfiguration(AsEventHandler::class, static function (ChildDefinition $definition, AsEventHandler $handler): void {
            $definition->addTag(EventHandlers::TAG, ['type' => $handler->type]);
        });
        $services->set(KafkaLog::class)
            ->args([service('logger')])
            ->tag('monolog.logger', ['channel' => KafkaLog::CHANNEL]);
        $services->set(DbalInboxRepository::class)->args([$connection, inline_service(NativeClock::class)]);
        $services->alias(InboxRepository::class, DbalInboxRepository::class);

        $secrets = is_array($config['secrets'] ?? null) ? $config['secrets'] : [];
        if (null !== ($secrets['public_key'] ?? null)) {
            $services->set(SecretSealer::class)->args([$secrets['public_key']]);
        }
        if (null !== ($secrets['private_key'] ?? null)) {
            $services->set(SecretOpener::class)->args([$secrets['private_key']]);
        }

        $relay = $config['relay'] ?? [];
        if (is_array($relay) && true === ($relay['enabled'] ?? false)) {
            $this->loadRelay($relay, $maxEventBytes, $container);
        }
        $consumer = $config['consumer'] ?? [];
        $consumes = is_array($consumer) && true === ($consumer['enabled'] ?? false);
        if ($consumes) {
            $this->loadConsumer($consumer, $directory, $topics, $container, $builder);
        }
        $replay = $config['replay'] ?? [];
        if (is_array($replay) && true === ($replay['enabled'] ?? false)) {
            if (!$consumes) {
                throw new LogicException('platform_messaging.replay replays the dead letters of the consumer; configure platform_messaging.consumer.');
            }
            $this->loadReplay($replay, $consumer, $container);
        }
    }

    private function consumer(): ArrayNodeDefinition
    {
        $consumer = new TreeBuilder('consumer')->getRootNode();
        $consumer
            ->info('The event consumer, the command events:consume; it needs platform_persistence.system_connection, through which it prunes the inbox')
            ->canBeEnabled()
            ->children()
                ->scalarNode('brokers')->info('bootstrap.servers of librdkafka')->isRequired()->cannotBeEmpty()->end()
                ->scalarNode('group')->info('The consumer group, <service>.<consumer>')->isRequired()->cannotBeEmpty()->end()
                ->arrayNode('topics')
                    ->info('The topics the consumer reads, each a channel of the catalog with its dead-letter topic <topic>.dlq')
                    ->isRequired()
                    ->requiresAtLeastOneElement()
                    ->scalarPrototype()->cannotBeEmpty()->end()
                ->end()
                ->integerNode('attempts')->info('How often a failing handler runs before its event is dead-lettered; transient failures do not count')->defaultValue(5)->min(1)->end()
                ->integerNode('backoff')->info('Milliseconds after the first failed attempt, doubled after each further one')->defaultValue(1000)->min(1)->end()
                ->integerNode('max_backoff')->info('The longest pause between two attempts, in milliseconds')->defaultValue(30000)->min(1)->end()
                ->integerNode('poll_timeout')->info('Milliseconds one poll waits for a record')->defaultValue(500)->min(1)->end()
                ->integerNode('metrics_interval')->info('Milliseconds between two exports of the metrics')->defaultValue(5000)->min(1)->end()
                ->arrayNode('inbox')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('retention')->info('Days the inbox keeps a processed event; longer than any redelivery, the retention of the topics included')->defaultValue(30)->min(1)->end()
                        ->integerNode('prune_interval')->info('Milliseconds between two prunings of the inbox')->defaultValue(3600000)->min(1)->end()
                        ->integerNode('prune_batch')->info('Inbox rows deleted at once, between two polls')->defaultValue(1000)->min(1)->max(100000)->end()
                    ->end()
                ->end()
                ->arrayNode('settings')
                    ->info('More librdkafka settings of the consumer and the producer of dead letters, such as max.poll.interval.ms or security.protocol; those the consumer depends on cannot be changed')
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->scalarPrototype()->end()
                    ->validate()
                        ->ifTrue(static fn(array $settings): bool => [] !== array_intersect_key($settings, KafkaEventSource::SETTINGS + KafkaEventSource::RESERVED + KafkaDeadLetters::SETTINGS))
                        ->thenInvalid('The consumer sets %s itself.')
                    ->end()
                ->end()
            ->end();

        return $consumer;
    }

    /**
     * @param array<array-key, mixed> $consumer
     * @param array<string, string>   $topics   by event type
     */
    private function loadConsumer(array $consumer, string $contracts, array $topics, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $consumed = array_values(array_filter(is_array($consumer['topics'] ?? null) ? $consumer['topics'] : [], is_string(...)));
        foreach ($consumed as $topic) {
            if (!in_array($topic, $topics, true)) {
                throw new LogicException(sprintf('The consumer reads %s, which no channel of the event catalog %s/asyncapi.json carries.', $topic, $contracts));
            }
        }
        $builder->setParameter(EventHandlerPass::CONTRACTS, $contracts);
        $builder->setParameter(EventHandlerPass::CATALOG, $topics);
        $builder->setParameter(EventHandlerPass::CONSUMED, $consumed);
        $group = is_string($consumer['group'] ?? null) ? $consumer['group'] : '';
        $settings = ['bootstrap.servers' => $consumer['brokers'] ?? ''] + (is_array($consumer['settings'] ?? null) ? $consumer['settings'] : []);
        $inbox = is_array($consumer['inbox'] ?? null) ? $consumer['inbox'] : [];

        $services = $container->services();
        $services->set(EventHandlers::class)->args([tagged_locator(EventHandlers::TAG, 'type')]);
        $services->set(EventDecoder::class)->args([$contracts, service(EventHandlers::class)]);
        $services->set(KafkaEventSource::class)->args([['group.id' => $group] + $settings, $consumed, service('logger'), service(KafkaLog::class)]);
        $services->alias(EventSource::class, KafkaEventSource::class);
        $services->set(KafkaDeadLetters::class)->args([array_diff_key($settings, array_flip(['max.poll.interval.ms', 'session.timeout.ms', 'heartbeat.interval.ms'])), service(KafkaLog::class)]);
        $services->alias(DeadLetters::class, KafkaDeadLetters::class);
        $services->set(ConsumedEventUser::class)->tag('kernel.reset', ['method' => 'reset']);
        $services->alias(RepresentedUser::class, ConsumedEventUser::class);
        $services->set(TenantEventProcessor::class)->args([
            service(TenantContext::class),
            service(TenantTransaction::class),
            service(InboxRepository::class),
            service(ConsumedEventUser::class),
            service('services_resetter'),
        ]);
        $services->alias(EventProcessor::class, TenantEventProcessor::class);
        $services->set(DbalInboxRetentionRepository::class)->args([service(SystemConnection::class)]);
        $services->alias(InboxRetentionRepository::class, DbalInboxRetentionRepository::class);
        $services->set(ConsumerMetrics::class)->args([inline_service()->factory([Globals::class, 'meterProvider']), $group]);
        $services->set(Consumer::class)->args([
            service(EventSource::class),
            service(EventDecoder::class),
            service(EventHandlers::class),
            service(EventProcessor::class),
            service(DeadLetters::class),
            service(InboxRetentionRepository::class),
            service(ConsumerMetrics::class),
            inline_service(NativeClock::class),
            service('logger'),
            inline_service(ConsumerOptions::class)->args([
                '$group' => $group,
                '$attempts' => $consumer['attempts'] ?? 5,
                '$backoff' => $consumer['backoff'] ?? 1000,
                '$maxBackoff' => $consumer['max_backoff'] ?? 30000,
                '$pollTimeout' => $consumer['poll_timeout'] ?? 500,
                '$metricsInterval' => $consumer['metrics_interval'] ?? 5000,
                '$inboxRetention' => $inbox['retention'] ?? 30,
                '$pruneInterval' => $inbox['prune_interval'] ?? 3600000,
                '$pruneBatch' => $inbox['prune_batch'] ?? 1000,
            ]),
        ]);
        $services->set(ConsumeCommand::class)
            ->args([service(Consumer::class)])
            ->tag('console.command', ['command' => ConsumeCommand::NAME, 'description' => ConsumeCommand::DESCRIPTION]);
    }

    /**
     * @param array<array-key, mixed> $replay
     * @param array<array-key, mixed> $consumer
     */
    private function loadReplay(array $replay, array $consumer, ContainerConfigurator $container): void
    {
        $group = is_string($consumer['group'] ?? null) ? $consumer['group'] : '';
        $replayGroup = is_string($replay['group'] ?? null) ? $replay['group'] : '';
        if ($replayGroup === $group) {
            throw new LogicException(sprintf('The replay commits its offsets in a group of its own, not in %s of the consumer.', $group));
        }
        $settings = ['bootstrap.servers' => $consumer['brokers'] ?? ''] + (is_array($consumer['settings'] ?? null) ? $consumer['settings'] : []);

        $services = $container->services();
        $services->set(KafkaDeadLetterStream::class)->args([['group.id' => $replayGroup] + $settings, service('logger'), service(KafkaLog::class)]);
        $services->alias(DeadLetterStream::class, KafkaDeadLetterStream::class);
        $services->set(KafkaReplayPublisher::class)->args([array_diff_key($settings, array_flip(['max.poll.interval.ms', 'session.timeout.ms', 'heartbeat.interval.ms'])), service(KafkaLog::class)]);
        $services->alias(ReplayPublisher::class, KafkaReplayPublisher::class);
        $services->set(ReplayMetrics::class)->args([inline_service()->factory([Globals::class, 'meterProvider']), $replayGroup]);
        $services->set(DeadLetterReplay::class)->args([
            service(DeadLetterStream::class),
            service(ReplayPublisher::class),
            service(ReplayMetrics::class),
            service('logger'),
            inline_service(ReplayOptions::class)->args([
                '$group' => $group,
                '$topics' => array_values(array_filter(is_array($consumer['topics'] ?? null) ? $consumer['topics'] : [], is_string(...))),
                '$timeout' => $replay['timeout'] ?? 30000,
            ]),
        ]);
    }

    /** @param array<array-key, mixed> $config */
    private function loadBestEffort(array $config, int $maxEventBytes, ContainerConfigurator $container): void
    {
        $producer = is_array($config['producer'] ?? null) ? $config['producer'] : [];
        $services = $container->services();
        $services->set(KafkaBestEffortPublisher::class)->args([
            ['bootstrap.servers' => $config['brokers'] ?? ''] + $producer,
            $maxEventBytes,
            $config['flush_timeout'] ?? KafkaBestEffortPublisher::DEFAULT_FLUSH_TIMEOUT,
            service(KafkaLog::class),
        ]);
        $services->alias(BestEffortPublisher::class, KafkaBestEffortPublisher::class);
    }

    /** @param array<array-key, mixed> $relay */
    private function loadRelay(array $relay, int $maxEventBytes, ContainerConfigurator $container): void
    {
        $producer = is_array($relay['producer'] ?? null) ? $relay['producer'] : [];
        KafkaPublisher::assertTakes($producer, $maxEventBytes);
        $services = $container->services();
        $services->set(DbalOutboxRepository::class)->args([service(SystemConnection::class)]);
        $services->alias(OutboxRepository::class, DbalOutboxRepository::class);
        $services->set(AdvisoryLeaderLock::class)
            ->args([service(SystemConnection::class)])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->alias(LeaderLock::class, AdvisoryLeaderLock::class);
        $services->set(KafkaPublisher::class)
            ->args([['bootstrap.servers' => $relay['brokers'] ?? ''] + $producer, $maxEventBytes, service(KafkaLog::class)])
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
