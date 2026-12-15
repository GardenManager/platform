<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit;

use GardenManager\Platform\Messaging\Outbox\EventTopics;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use GardenManager\Platform\Messaging\PlatformMessagingBundle;
use GardenManager\Platform\Messaging\Relay\KafkaPublisher;
use GardenManager\Platform\Messaging\Relay\OutboxRelayCommand;
use GardenManager\Platform\Messaging\Relay\Relay;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

#[CoversClass(PlatformMessagingBundle::class)]
final class PlatformMessagingBundleTest extends TestCase
{
    public function testTheTopicsComeFromTheCatalogOfTheRepository(): void
    {
        $container = $this->load();

        self::assertSame([['audit.sample.recorded.v1' => 'audit.events.v1']], $container->getDefinition(EventTopics::class)->getArguments());
        self::assertContainsEquals(new FileResource(dirname(__DIR__, 4) . '/contracts/events/asyncapi.json'), $container->getResources());
    }

    #[TestWith(['test', '%kernel.project_dir%/../../contracts/events'])]
    #[TestWith(['prod', null])]
    public function testOnlyTheTestEnvironmentChecksTheEventsAgainstTheirContracts(string $environment, ?string $contracts): void
    {
        self::assertSame($contracts, $this->load(environment: $environment)->getDefinition(OutboxEmitter::class)->getArgument(6));
    }

    public function testAMissingCatalogStopsTheContainer(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('/nowhere/asyncapi.json cannot be read.');

        $this->load(['contracts' => '%kernel.project_dir%/nowhere']);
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
    public function testTheSettingsTheRelayDependsOnCannotBeChanged(string $setting): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('The relay sets');

        $this->load(['relay' => ['brokers' => 'kafka:9092', 'producer' => [$setting => '1']]]);
    }

    public function testABatchFitsTheParametersOfOneStatement(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->load(['relay' => ['brokers' => 'kafka:9092', 'batch_size' => 10001]]);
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
