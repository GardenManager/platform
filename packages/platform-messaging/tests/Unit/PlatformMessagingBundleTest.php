<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit;

use GardenManager\Platform\Messaging\BestEffort\BestEffortPublisher;
use GardenManager\Platform\Messaging\BestEffort\KafkaBestEffortPublisher;
use GardenManager\Platform\Messaging\Consumer\ConsumeCommand;
use GardenManager\Platform\Messaging\Consumer\Consumer;
use GardenManager\Platform\Messaging\Consumer\DbalInboxRepository;
use GardenManager\Platform\Messaging\Consumer\KafkaDeadLetters;
use GardenManager\Platform\Messaging\Consumer\KafkaEventSource;
use GardenManager\Platform\Messaging\DeadLetter\DeadLetterReplay;
use GardenManager\Platform\Messaging\DeadLetter\KafkaDeadLetterStream;
use GardenManager\Platform\Messaging\DeadLetter\KafkaReplayPublisher;
use GardenManager\Platform\Messaging\DeadLetter\ReplayMetrics;
use GardenManager\Platform\Messaging\DependencyInjection\EventHandlerPass;
use GardenManager\Platform\Messaging\Kafka\KafkaLog;
use GardenManager\Platform\Messaging\Outbox\EventEncoder;
use GardenManager\Platform\Messaging\Outbox\EventTopics;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use GardenManager\Platform\Messaging\PlatformMessagingBundle;
use GardenManager\Platform\Messaging\Relay\KafkaPublisher;
use GardenManager\Platform\Messaging\Relay\OutboxRelayCommand;
use GardenManager\Platform\Messaging\Relay\Relay;
use GardenManager\Platform\Messaging\Secret\SecretOpener;
use GardenManager\Platform\Messaging\Secret\SecretSealer;
use GardenManager\Platform\Messaging\Tests\Unit\Outbox\EventTopicsTest;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

#[CoversClass(PlatformMessagingBundle::class)]
final class PlatformMessagingBundleTest extends TestCase
{
    public function testTheTopicsComeFromTheCatalogOfTheRepository(): void
    {
        $container = $this->load();

        self::assertSame([EventTopicsTest::CATALOG], $container->getDefinition(EventTopics::class)->getArguments());
        self::assertContainsEquals(new FileResource(dirname(__DIR__, 4) . '/contracts/events/asyncapi.json'), $container->getResources());
    }

    #[TestWith(['test', '%kernel.project_dir%/../../contracts/events'])]
    #[TestWith(['prod', null])]
    public function testOnlyTheTestEnvironmentChecksTheEventsAgainstTheirContracts(string $environment, ?string $contracts): void
    {
        self::assertSame($contracts, $this->load(environment: $environment)->getDefinition(EventEncoder::class)->getArgument(4));
    }

    /**
     * @param array<string, int> $config
     */
    #[TestWith([[], OutboxEmitter::DEFAULT_MAX_EVENT_BYTES])]
    #[TestWith([['max_event_bytes' => 65536], 65536])]
    public function testTheEmitterAndTheProducerOfTheRelayTakeTheSameLargestEvent(array $config, int $largest): void
    {
        $container = $this->load(['relay' => ['brokers' => 'kafka:9092']] + $config);

        self::assertSame($largest, $container->getDefinition(EventEncoder::class)->getArgument(2));
        self::assertSame($largest, $container->getDefinition(KafkaPublisher::class)->getArgument(1));
    }

    /**
     * @param array<string, int> $config
     */
    #[TestWith([['max_event_bytes' => 262144], '256'])]
    #[TestWith([['max_event_bytes' => 65536], '64'])]
    public function testTheQueueOfTheProducerTakesARecordOfTheLargestEvent(array $config, string $kilobytes): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('queue.buffering.max.kbytes must be at least');

        $this->load(['relay' => ['brokers' => 'kafka:9092', 'producer' => ['queue.buffering.max.kbytes' => $kilobytes]]] + $config);
    }

    #[TestWith(['257'])]
    #[TestWith(['%env(RELAY_QUEUE_KILOBYTES)%'])]
    public function testAQueueThatTakesARecordOfTheLargestEventIsAccepted(string $kilobytes): void
    {
        $container = $this->load(['relay' => ['brokers' => 'kafka:9092', 'producer' => ['queue.buffering.max.kbytes' => $kilobytes]]]);

        self::assertSame(['bootstrap.servers' => 'kafka:9092', 'queue.buffering.max.kbytes' => $kilobytes], $container->getDefinition(KafkaPublisher::class)->getArgument(0));
    }

    #[TestWith([1023])]
    #[TestWith([983041])]
    public function testTheLargestEventStaysWithinWhatTheBrokerAndTheTopicsAccept(int $largest): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->load(['max_event_bytes' => $largest]);
    }

    public function testAMissingCatalogStopsTheContainer(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('/nowhere/asyncapi.json cannot be read.');

        $this->load(['contracts' => '%kernel.project_dir%/nowhere']);
    }

    /**
     * @param array<string, string> $keys
     */
    #[TestWith([[], false, false])]
    #[TestWith([['public_key' => 'public'], true, false])]
    #[TestWith([['private_key' => 'private'], false, true])]
    public function testAServiceSealsWithAPublicKeyAndOpensWithAPrivateOne(array $keys, bool $seals, bool $opens): void
    {
        $container = $this->load(['secrets' => $keys]);

        self::assertSame([$seals, $opens], [$container->hasDefinition(SecretSealer::class), $container->hasDefinition(SecretOpener::class)]);
    }

    public function testWithoutTheRelayThereIsNoRelayCommand(): void
    {
        $container = $this->load();

        self::assertFalse($container->has(Relay::class));
        self::assertFalse($container->has(OutboxRelayCommand::class));
    }

    public function testTheRelayIsACommandWithTheBrokersAndProducerSettings(): void
    {
        $container = $this->load(['relay' => ['brokers' => 'kafka:9092', 'producer' => ['security.protocol' => 'ssl']]]);

        self::assertSame([['command' => 'outbox:relay', 'description' => OutboxRelayCommand::DESCRIPTION]], $container->getDefinition(OutboxRelayCommand::class)->getTag('console.command'));
        self::assertSame(['bootstrap.servers' => 'kafka:9092', 'security.protocol' => 'ssl'], $container->getDefinition(KafkaPublisher::class)->getArgument(0));
        $options = $container->getDefinition(Relay::class)->getArgument(6);
        self::assertInstanceOf(Definition::class, $options);
        self::assertSame(['$batchSize' => 500, '$pollInterval' => 250, '$lockInterval' => 1000, '$shutdownTimeout' => 10000, '$metricsInterval' => 5000], $options->getArguments());
    }

    #[TestWith(['enable.idempotence'])]
    #[TestWith(['acks'])]
    #[TestWith(['enable.gapless.guarantee'])]
    #[TestWith(['message.timeout.ms'])]
    #[TestWith(['partitioner'])]
    #[TestWith(['bootstrap.servers'])]
    #[TestWith(['delivery.report.only.error'])]
    #[TestWith(['message.max.bytes'])]
    public function testTheSettingsTheRelayDependsOnCannotBeChanged(string $setting): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('The relay sets');

        $this->load(['relay' => ['brokers' => 'kafka:9092', 'producer' => [$setting => '1']]]);
    }

    public function testTheBestEffortPublisherIsThereOnlyWithItsBrokers(): void
    {
        self::assertFalse($this->load()->has(BestEffortPublisher::class));

        $container = $this->load(['best_effort' => ['brokers' => 'kafka:9092', 'producer' => ['security.protocol' => 'ssl']]]);

        self::assertSame(KafkaBestEffortPublisher::class, (string) $container->getAlias(BestEffortPublisher::class));
        self::assertSame(
            [['bootstrap.servers' => 'kafka:9092', 'security.protocol' => 'ssl'], OutboxEmitter::DEFAULT_MAX_EVENT_BYTES, 100],
            array_slice($container->getDefinition(KafkaBestEffortPublisher::class)->getArguments(), 0, 3),
        );
    }

    #[TestWith(['enable.idempotence'])]
    #[TestWith(['linger.ms'])]
    #[TestWith(['bootstrap.servers'])]
    #[TestWith(['message.max.bytes'])]
    public function testTheSettingsTheBestEffortPublisherDependsOnCannotBeChanged(string $setting): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('The best-effort publisher sets');

        $this->load(['best_effort' => ['brokers' => 'kafka:9092', 'producer' => [$setting => '1']]]);
    }

    public function testABatchFitsTheParametersOfOneStatement(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->load(['relay' => ['brokers' => 'kafka:9092', 'batch_size' => 10001]]);
    }

    public function testWithoutTheConsumerThereIsAnInboxButNoConsumeCommand(): void
    {
        $container = $this->load();

        self::assertTrue($container->has(DbalInboxRepository::class));
        self::assertFalse($container->has(Consumer::class));
        self::assertFalse($container->has(ConsumeCommand::class));
        self::assertFalse($container->hasParameter(EventHandlerPass::CONSUMED));
    }

    public function testTheConsumerIsACommandThatReadsItsTopicsInItsGroup(): void
    {
        $container = $this->load(['consumer' => [
            'brokers' => 'kafka:9092',
            'group' => 'audit.ingest',
            'topics' => ['audit.events.v1'],
            'settings' => ['max.poll.interval.ms' => '600000', 'security.protocol' => 'ssl'],
        ]]);

        self::assertSame([['command' => 'events:consume', 'description' => ConsumeCommand::DESCRIPTION]], $container->getDefinition(ConsumeCommand::class)->getTag('console.command'));
        self::assertSame([
            ['group.id' => 'audit.ingest', 'bootstrap.servers' => 'kafka:9092', 'max.poll.interval.ms' => '600000', 'security.protocol' => 'ssl'],
            ['audit.events.v1'],
        ], array_slice($container->getDefinition(KafkaEventSource::class)->getArguments(), 0, 2));
        self::assertSame(['bootstrap.servers' => 'kafka:9092', 'security.protocol' => 'ssl'], $container->getDefinition(KafkaDeadLetters::class)->getArgument(0));
        $options = $container->getDefinition(Consumer::class)->getArgument(9);
        self::assertInstanceOf(Definition::class, $options);
        self::assertSame([
            '$group' => 'audit.ingest',
            '$attempts' => 5,
            '$backoff' => 1000,
            '$maxBackoff' => 30000,
            '$pollTimeout' => 500,
            '$metricsInterval' => 5000,
            '$inboxRetention' => 30,
            '$pruneInterval' => 3600000,
            '$pruneBatch' => 1000,
        ], $options->getArguments());
        self::assertSame(['audit.events.v1'], $container->getParameter(EventHandlerPass::CONSUMED));
        self::assertSame(EventTopicsTest::CATALOG, $container->getParameter(EventHandlerPass::CATALOG));
    }

    public function testTheConsumerReadsOnlyTopicsThatCarryEventsOfTheCatalog(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('The consumer reads audit.events.v1.dlq, which no channel of the event catalog');

        $this->load(['consumer' => ['brokers' => 'kafka:9092', 'group' => 'audit.ingest', 'topics' => ['audit.events.v1.dlq']]]);
    }

    #[TestWith(['enable.auto.commit'])]
    #[TestWith(['enable.auto.offset.store'])]
    #[TestWith(['auto.offset.reset'])]
    #[TestWith(['partition.assignment.strategy'])]
    #[TestWith(['enable.partition.eof'])]
    #[TestWith(['bootstrap.servers'])]
    #[TestWith(['group.id'])]
    #[TestWith(['acks'])]
    #[TestWith(['message.timeout.ms'])]
    public function testTheSettingsTheConsumerDependsOnCannotBeChanged(string $setting): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('The consumer sets');

        $this->load(['consumer' => ['brokers' => 'kafka:9092', 'group' => 'audit.ingest', 'topics' => ['audit.events.v1'], 'settings' => [$setting => '1']]]);
    }

    /**
     * @param array<string, mixed> $consumer
     */
    #[TestWith([['group' => 'audit.ingest', 'topics' => ['audit.events.v1']]])]
    #[TestWith([['brokers' => 'kafka:9092', 'topics' => ['audit.events.v1']]])]
    #[TestWith([['brokers' => 'kafka:9092', 'group' => 'audit.ingest']])]
    #[TestWith([['brokers' => 'kafka:9092', 'group' => 'audit.ingest', 'topics' => []]])]
    public function testTheConsumerNeedsBrokersAGroupAndTopics(array $consumer): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->load(['consumer' => $consumer]);
    }

    public function testWithoutTheReplayThereIsNoReplay(): void
    {
        $container = $this->load(['consumer' => ['brokers' => 'kafka:9092', 'group' => 'audit.entries', 'topics' => ['audit.events.v1']]]);

        self::assertFalse($container->has(DeadLetterReplay::class));
    }

    public function testTheReplayReadsTheDeadLettersOfTheConsumerInAGroupOfItsOwn(): void
    {
        $container = $this->load([
            'consumer' => [
                'brokers' => 'kafka:9092',
                'group' => 'audit.entries',
                'topics' => ['audit.events.v1'],
                'settings' => ['max.poll.interval.ms' => '600000', 'security.protocol' => 'ssl'],
            ],
            'replay' => ['group' => 'audit.replay'],
        ]);

        self::assertSame(
            ['group.id' => 'audit.replay', 'bootstrap.servers' => 'kafka:9092', 'max.poll.interval.ms' => '600000', 'security.protocol' => 'ssl'],
            $container->getDefinition(KafkaDeadLetterStream::class)->getArgument(0),
        );
        self::assertSame(['bootstrap.servers' => 'kafka:9092', 'security.protocol' => 'ssl'], $container->getDefinition(KafkaReplayPublisher::class)->getArgument(0));
        self::assertSame('audit.replay', $container->getDefinition(ReplayMetrics::class)->getArgument(1));
        $options = $container->getDefinition(DeadLetterReplay::class)->getArgument(4);
        self::assertInstanceOf(Definition::class, $options);
        self::assertSame(['$group' => 'audit.entries', '$topics' => ['audit.events.v1'], '$timeout' => 30000], $options->getArguments());
    }

    public function testEveryKafkaClientLogsThroughTheKafkaChannel(): void
    {
        $container = $this->load([
            'relay' => ['brokers' => 'kafka:9092'],
            'consumer' => ['brokers' => 'kafka:9092', 'group' => 'audit.entries', 'topics' => ['audit.events.v1']],
            'replay' => ['group' => 'audit.replay'],
        ]);

        self::assertSame([['channel' => 'kafka']], $container->getDefinition(KafkaLog::class)->getTag('monolog.logger'));
        self::assertEquals(new Reference('logger'), $container->getDefinition(KafkaLog::class)->getArgument(0));
        $log = new Reference(KafkaLog::class);
        self::assertEquals($log, $container->getDefinition(KafkaPublisher::class)->getArgument(2));
        self::assertEquals($log, $container->getDefinition(KafkaEventSource::class)->getArgument(3));
        self::assertEquals($log, $container->getDefinition(KafkaDeadLetters::class)->getArgument(1));
        self::assertEquals($log, $container->getDefinition(KafkaDeadLetterStream::class)->getArgument(2));
        self::assertEquals($log, $container->getDefinition(KafkaReplayPublisher::class)->getArgument(1));
    }

    public function testTheReplayNeedsTheConsumer(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('platform_messaging.replay replays the dead letters of the consumer');

        $this->load(['replay' => ['group' => 'audit.replay']]);
    }

    public function testTheReplayNeedsAGroupOtherThanThatOfTheConsumer(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('The replay commits its offsets in a group of its own, not in audit.entries of the consumer.');

        $this->load([
            'consumer' => ['brokers' => 'kafka:9092', 'group' => 'audit.entries', 'topics' => ['audit.events.v1']],
            'replay' => ['group' => 'audit.entries'],
        ]);
    }

    public function testTheReplayNeedsAGroup(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->load([
            'consumer' => ['brokers' => 'kafka:9092', 'group' => 'audit.entries', 'topics' => ['audit.events.v1']],
            'replay' => ['enabled' => true],
        ]);
    }

    public function testTheRelayNeedsBrokers(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->load(['relay' => ['enabled' => true]]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config = [], string $environment = 'test'): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', $environment);
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setParameter('kernel.project_dir', dirname(__DIR__, 2));
        $extension = new PlatformMessagingBundle()->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([$config], $container);

        return $container;
    }
}
