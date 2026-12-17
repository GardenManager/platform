<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Integration\Consumer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use GardenManager\Platform\Messaging\Consumer\ConsumeCommand;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventDecoder;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\Consumer\EventProcessor;
use GardenManager\Platform\Messaging\Consumer\ProcessOutcome;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\Consumer\TenantEventProcessor;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\ConsumerKernel;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\SampleHandler;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\Samples;
use GardenManager\Platform\Messaging\Tests\Fixture\InboxTables;
use GardenManager\Platform\Messaging\Tests\Fixture\OutboxTable;
use GardenManager\Platform\Tenancy\TenantContext;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Uid\Ulid;

/**
 * The tenant processor in the fixture kernel of the consumer check, with the sample handler, on platform_test.
 */
#[CoversClass(TenantEventProcessor::class)]
final class ConsumerKernelTest extends TestCase
{
    private ConsumerKernel $kernel;
    private ContainerInterface $container;
    private Connection $app;

    protected function setUp(): void
    {
        $_SERVER['KAFKA_BROKERS'] = 'kafka:9092';
        InboxTables::create();
        $this->kernel = new ConsumerKernel('test');
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        $this->container = $container;
        $this->app = OutboxTable::app();
    }

    protected function tearDown(): void
    {
        $this->app->close();
        $this->kernel->shutdown();
        unset($_SERVER['KAFKA_BROKERS']);
    }

    public function testAnEventIsHandledOnceInItsTenantAndItsTrace(): void
    {
        $event = $this->event(Samples::record(0, version: 2));

        self::assertSame(ProcessOutcome::Handled, $this->traced(fn(): ProcessOutcome => $this->process($event)));
        self::assertSame(ProcessOutcome::HeldByInbox, $this->traced(fn(): ProcessOutcome => $this->process($event)));

        self::assertSame([[$event->id->toRfc4122(), $event->aggregateId->toRfc4122(), 2, Samples::TRACE_ID]], $this->samples($event->tenantId));
        self::assertSame([$event->id->toRfc4122()], $this->inbox($event->tenantId));
        self::assertSame([], $this->samples(new Ulid()));
        self::assertNull($this->service(TenantContext::class)->current());
    }

    public function testAHandlerCannotWriteIntoAnotherTenantAndItsEventStaysUnclaimed(): void
    {
        $other = new Ulid();
        $event = $this->event(Samples::record(0, changes: ['data' => ['resourceId' => new Ulid()->toBase32(), 'details' => ['reason' => 'other-tenant', 'labels' => [$other->toBase32()]]]]));

        try {
            $this->process($event);
            self::fail('The handler wrote into another tenant.');
        } catch (DriverException $exception) {
            self::assertSame('42501', $exception->getSQLState());
        }

        self::assertSame([], $this->samples($other));
        self::assertSame([], $this->samples($event->tenantId));
        self::assertSame([], $this->inbox($event->tenantId));
        self::assertNull($this->service(TenantContext::class)->current());
    }

    public function testAFailedAttemptLeavesNothingBehindAndTheNextOneHandlesTheEvent(): void
    {
        $event = $this->event(Samples::record(0, changes: ['data' => ['resourceId' => new Ulid()->toBase32(), 'details' => ['reason' => 'fail-twice', 'labels' => []]]]));

        foreach ([1, 2] as $attempt) {
            try {
                $this->process($event);
                self::fail('Attempt ' . $attempt . ' succeeded.');
            } catch (RuntimeException $exception) {
                self::assertStringStartsWith(sprintf('Attempt %d of the sample', $attempt), $exception->getMessage());
            }
            self::assertSame([], $this->inbox($event->tenantId));
        }
        self::assertSame(ProcessOutcome::Handled, $this->process($event));

        self::assertCount(1, $this->samples($event->tenantId));
        self::assertSame([$event->id->toRfc4122()], $this->inbox($event->tenantId));
    }

    public function testAnEventTheInboxForgotIsClaimedAgainWhenItsHandlerFindsItProcessedBefore(): void
    {
        $event = $this->event(Samples::record(0, changes: ['data' => ['resourceId' => new Ulid()->toBase32(), 'details' => ['reason' => 'once', 'labels' => []]]]));
        self::assertSame(ProcessOutcome::Handled, $this->process($event));
        $this->forget($event);

        self::assertSame(ProcessOutcome::AlreadyProcessed, $this->process($event));

        self::assertCount(1, $this->samples($event->tenantId));
        self::assertSame([$event->id->toRfc4122()], $this->inbox($event->tenantId));
        self::assertNull($this->service(TenantContext::class)->current());
        self::assertSame(ProcessOutcome::HeldByInbox, $this->process($event));
    }

    public function testTheSampleHandlerTakesTheSamplesAndTheConsoleHasALazyConsumeCommand(): void
    {
        self::assertInstanceOf(SampleHandler::class, $this->service(EventHandlers::class)->for(OutboxTable::TYPE));
        self::assertSame([OutboxTable::TYPE], $this->service(EventHandlers::class)->types());

        $command = new Application($this->kernel)->find(ConsumeCommand::NAME);

        self::assertInstanceOf(LazyCommand::class, $command);
        self::assertSame(ConsumeCommand::DESCRIPTION, $command->getDescription());
    }

    private function event(Record $record): ConsumedEvent
    {
        $event = $this->service(EventDecoder::class)->decode($record);
        self::assertInstanceOf(ConsumedEvent::class, $event);

        return $event;
    }

    private function process(ConsumedEvent $event): ProcessOutcome
    {
        $handler = $this->service(EventHandlers::class)->for($event->type);
        self::assertInstanceOf(EventHandler::class, $handler);

        return $this->service(EventProcessor::class)->process($event, $handler);
    }

    /**
     * Deletes the inbox row of the event, as the retention of the consumer does.
     */
    private function forget(ConsumedEvent $event): void
    {
        $system = OutboxTable::system();
        try {
            $system->delete('inbox', ['id' => $event->id->toRfc4122()]);
        } finally {
            $system->close();
        }
    }

    /**
     * @param callable(): ProcessOutcome $work
     */
    private function traced(callable $work): ProcessOutcome
    {
        $scope = Span::wrap(SpanContext::createFromRemoteParent(Samples::TRACE_ID, Samples::PARENT_ID))->activate();
        try {
            return $work();
        } finally {
            $scope->detach();
        }
    }

    /**
     * @return list<list<mixed>>
     */
    private function samples(?Ulid $tenant): array
    {
        OutboxTable::begin($this->app, $tenant);
        try {
            return $this->app->fetchAllNumeric('SELECT id, aggregate, version, trace_id FROM consumer_sample ORDER BY handled');
        } finally {
            $this->app->rollBack();
        }
    }

    /**
     * @return list<mixed>
     */
    private function inbox(?Ulid $tenant): array
    {
        OutboxTable::begin($this->app, $tenant);
        try {
            return $this->app->fetchFirstColumn('SELECT id FROM inbox');
        } finally {
            $this->app->rollBack();
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = $this->container->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
