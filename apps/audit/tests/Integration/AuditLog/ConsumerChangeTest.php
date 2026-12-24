<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\AuditLog;

use GardenManager\Audit\AuditLog\Infrastructure\Messaging\DataChangedHandler;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditEvents;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditLogTables;
use GardenManager\Audit\Tests\Fixture\AuditLog\ChangeProbeCommand;
use GardenManager\Audit\Tests\Fixture\AuditLog\ChangeProbeCommandHandler;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\ConsumedEventUser;
use GardenManager\Platform\Messaging\Consumer\EventDecoder;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\Consumer\EventProcessor;
use GardenManager\Platform\Messaging\Consumer\ProcessOutcome;
use GardenManager\Platform\Messaging\Consumer\Record;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * A change that a consumer makes while it handles the event of someone else, from its command through the outbox and the
 * audit consumer to the entry of the audit log.
 */
#[CoversClass(ConsumedEventUser::class)]
#[CoversClass(DataChangedHandler::class)]
final class ConsumerChangeTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{array<string, string>, string|null}>
     */
    public static function causes(): iterable
    {
        yield 'the event of a user' => [['actor' => AuditEvents::ACTOR], AuditEvents::ACTOR];
        yield 'the event of a service for a user' => [['actor' => AuditEvents::SERVICE, 'onbehalfof' => AuditEvents::ACTOR], AuditEvents::ACTOR];
        yield 'the event of a service on its own' => [['actor' => AuditEvents::SERVICE], null];
    }

    /**
     * @param array<string, string> $envelope
     */
    #[DataProvider('causes')]
    public function testTheEntryNamesTheServiceAndTheUserWhoseEventItHandled(array $envelope, ?string $user): void
    {
        $cause = AuditEvents::event($envelope);
        $tenant = $cause['tenant'] ?? null;
        self::assertIsString($tenant);
        $handler = new readonly class ($this->service(CommandBus::class)) implements EventHandler {
            public function __construct(private CommandBus $commands) {}

            public function handle(ConsumedEvent $event): void
            {
                $this->commands->dispatch(new ChangeProbeCommand(Principal::service('audit'), $event->tenantId ?? new Ulid(), new Ulid()));
            }
        };

        self::assertSame(ProcessOutcome::Handled, $this->process(AuditEvents::record($cause), $handler));
        $emitted = AuditLogTables::outboxOf(Ulid::fromString($tenant), DataChangedHandler::TYPE);
        self::assertCount(1, $emitted);
        self::assertSame(ProcessOutcome::Handled, $this->process(new Record(AuditEvents::TOPIC, 0, 1, null, $emitted[0], [])));

        $event = json_decode($emitted[0], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($event);
        self::assertIsString($event['id'] ?? null);
        $entry = AuditLogTables::entryOf(Ulid::fromString($event['id']));
        self::assertSame(['service:audit', $user, ChangeProbeCommandHandler::RESOURCE], [$entry['actor'], $entry['on_behalf_of'], $entry['resource_type']]);
    }

    public function testTheUserOfAnEventIsForgottenOnceItIsHandled(): void
    {
        $this->process(AuditEvents::record(AuditEvents::event()), new readonly class implements EventHandler {
            public function handle(ConsumedEvent $event): void {}
        });

        self::assertNull($this->service(ConsumedEventUser::class)->forService(Principal::service('audit')));
    }

    private function process(Record $record, ?EventHandler $handler = null): ProcessOutcome
    {
        $event = $this->service(EventDecoder::class)->decode($record);
        self::assertInstanceOf(ConsumedEvent::class, $event);
        $handler ??= $this->service(EventHandlers::class)->for($event->type);
        self::assertInstanceOf(EventHandler::class, $handler);

        $scope = Span::wrap(SpanContext::create('4bf92f3577b34da6a3ce929d0e0e4736', '00f067aa0ba902b7'))->activate();
        try {
            return $this->service(EventProcessor::class)->process($event, $handler);
        } finally {
            $scope->detach();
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
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
