<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Integration\Consumer;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventDecoder;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\Consumer\EventProcessor;
use GardenManager\Platform\Messaging\Consumer\InvalidRecord;
use GardenManager\Platform\Messaging\Consumer\ProcessOutcome;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\Consumer\TenantEventProcessor;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\ConsumerKernel;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\RecordingHandler;
use GardenManager\Platform\Messaging\Tests\Fixture\InboxTables;
use GardenManager\Platform\Messaging\Tests\Fixture\OutboxTable;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Ulid;

/**
 * Facts of the cell, which belong to no tenant, in the fixture kernel of the consumer check with the recording handler
 * of the identity topic, on platform_test.
 */
#[CoversClass(TenantEventProcessor::class)]
#[CoversClass(EventDecoder::class)]
final class CellEventTest extends TestCase
{
    private const string TOPIC = 'identity.events.v1';
    private const string CELL = 'identity.organization.created.v1';
    private const string TENANT = 'identity.tenant.created.v1';
    private const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    private ConsumerKernel $kernel;
    private ContainerInterface $container;
    private Connection $app;

    protected function setUp(): void
    {
        $_SERVER['KAFKA_BROKERS'] = 'kafka:9092';
        InboxTables::create();
        $this->kernel = new ConsumerKernel('test', [self::TOPIC], [self::CELL, self::TENANT]);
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

    public function testAFactOfTheCellIsHandledOnceOutsideEveryTenant(): void
    {
        $event = $this->event(self::CELL, null, ['personal' => true]);
        self::assertNull($event->tenantId);

        self::assertSame(ProcessOutcome::Handled, $this->process($event));
        self::assertSame(ProcessOutcome::HeldByInbox, $this->process($event));

        self::assertSame([[null, $event->id->toRfc4122()]], $this->rows('consumer_sample', null));
        self::assertSame([[null, $event->id->toRfc4122()]], $this->rows('inbox', null));
        self::assertSame([], $this->rows('consumer_sample', new Ulid()));
        self::assertSame([], $this->rows('inbox', new Ulid()));
        self::assertNull($this->service(TenantContext::class)->current());
    }

    public function testAnEventOfATenantIsStillHandledInItsTenantAndOnlyThere(): void
    {
        $tenant = new Ulid();
        $event = $this->event(self::TENANT, $tenant, ['organizationId' => new Ulid()->toBase32(), 'status' => 'active']);

        self::assertSame(ProcessOutcome::Handled, $this->process($event));

        self::assertSame([[$tenant->toRfc4122(), $event->id->toRfc4122()]], $this->rows('consumer_sample', $tenant));
        self::assertSame([], $this->rows('consumer_sample', null));
    }

    public function testTheSchemaOfTheTypeDecidesWhetherAnEventHasATenant(): void
    {
        foreach ([
            'a fact of the cell with a tenant' => [self::CELL, new Ulid(), ['personal' => false]],
            'an event of a tenant without one' => [self::TENANT, null, ['organizationId' => new Ulid()->toBase32(), 'status' => 'active']],
        ] as $case => [$type, $tenant, $data]) {
            try {
                $this->service(EventDecoder::class)->decode($this->record($type, $tenant, $data));
                self::fail('The decoder took ' . $case . '.');
            } catch (InvalidRecord $exception) {
                self::assertStringContainsString('tenant', $exception->getMessage(), $case);
            }
        }
    }

    public function testTheRecordingHandlerTakesTheRecordedTypes(): void
    {
        self::assertInstanceOf(RecordingHandler::class, $this->service(EventHandlers::class)->for(self::CELL));
        self::assertEqualsCanonicalizing([self::CELL, self::TENANT], $this->service(EventHandlers::class)->types());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function event(string $type, ?Ulid $tenant, array $data): ConsumedEvent
    {
        $event = $this->service(EventDecoder::class)->decode($this->record($type, $tenant, $data));
        self::assertInstanceOf(ConsumedEvent::class, $event);

        return $event;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function record(string $type, ?Ulid $tenant, array $data): Record
    {
        $aggregate = $tenant ?? new Ulid();
        $event = [
            'specversion' => '1.0',
            'type' => $type,
            'source' => 'urn:gm:identity',
            'subject' => $aggregate->toRfc4122(),
            'id' => new Ulid()->toBase32(),
            'actor' => 'user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a',
            'aggregateversion' => 1,
            'traceparent' => self::TRACEPARENT,
            'data' => $data,
        ];
        if (null !== $tenant) {
            $event['tenant'] = $tenant->toBase32();
        }

        return new Record(self::TOPIC, 0, 0, $aggregate->toRfc4122(), json_encode($event, JSON_THROW_ON_ERROR), ['traceparent' => self::TRACEPARENT]);
    }

    private function process(ConsumedEvent $event): ProcessOutcome
    {
        $handler = $this->service(EventHandlers::class)->for($event->type);
        self::assertInstanceOf(EventHandler::class, $handler);

        return $this->service(EventProcessor::class)->process($event, $handler);
    }

    /**
     * The rows of $table that a transaction of $tenant, or outside every tenant, sees.
     *
     * @return list<list<mixed>>
     */
    private function rows(string $table, ?Ulid $tenant): array
    {
        OutboxTable::begin($this->app, $tenant);
        try {
            return $this->app->fetchAllNumeric(sprintf('SELECT tenant_id, id FROM %s ORDER BY id', $table));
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
