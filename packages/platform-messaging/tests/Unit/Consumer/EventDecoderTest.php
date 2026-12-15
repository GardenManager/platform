<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\Consumer;

use DateTimeZone;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\DeadLetterReason;
use GardenManager\Platform\Messaging\Consumer\EventDecoder;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\Consumer\InvalidRecord;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\NoHandler;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\Samples;
use GardenManager\Platform\Messaging\Tests\Fixture\OutboxTable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Uid\Ulid;

#[CoversClass(EventDecoder::class)]
#[CoversClass(InvalidRecord::class)]
final class EventDecoderTest extends TestCase
{
    private EventDecoder $decoder;

    protected function setUp(): void
    {
        $this->decoder = new EventDecoder(
            dirname(__DIR__, 5) . '/contracts/events',
            new EventHandlers(new ServiceLocator([OutboxTable::TYPE => static fn(): NoHandler => new NoHandler()])),
        );
    }

    public function testTheEventCarriesTheAttributesOfTheEnvelopeAndItsData(): void
    {
        $aggregate = new Ulid();
        $record = Samples::record(7, $aggregate, 3, ['onbehalfof' => 'user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a']);
        $event = $this->decode($record);
        $json = json_decode((string) $record->value, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);

        self::assertSame($json['id'] ?? null, $event->id->toBase32());
        self::assertSame($json['tenant'] ?? null, $event->tenantId?->toBase32());
        self::assertTrue($aggregate->equals($event->aggregateId));
        self::assertSame(OutboxTable::TYPE, $event->type);
        self::assertSame(3, $event->aggregateVersion);
        self::assertSame('service:consumer-check', $event->actor);
        self::assertSame('user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a', $event->onBehalfOf);
        self::assertSame(OutboxTable::TRACEPARENT, $event->traceparent);
        self::assertSame('2026-12-15T10:00:00+00:00', $event->time?->format(DATE_RFC3339));
        self::assertEquals((object) ['resourceId' => $aggregate->toBase32()], $event->data);
        self::assertSame($record, $event->record);
    }

    #[TestWith(['2026-12-15T10:00:00Z', '2026-12-15T10:00:00.000000'])]
    #[TestWith(['2026-12-15T11:30:00+01:30', '2026-12-15T10:00:00.000000'])]
    #[TestWith(['2026-12-15t09:59:59.25z', '2026-12-15T09:59:59.250000'])]
    public function testTheTimeOfTheEnvelopeIsItsInstant(string $time, string $utc): void
    {
        $event = $this->decode(Samples::record(0, changes: ['time' => $time]));

        self::assertSame($utc, $event->time?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u'));
    }

    public function testAnEventWithoutATimeHasNone(): void
    {
        self::assertNull($this->decode(Samples::record(0, changes: ['time' => null]))->time);
    }

    public function testTheDataFieldsOfANewerProducerThatTheSchemaDoesNotDeclareAreLeftOut(): void
    {
        $aggregate = new Ulid();
        $event = $this->decode(Samples::record(0, $aggregate, changes: ['data' => [
            'resourceId' => $aggregate->toBase32(),
            'details' => ['reason' => 'Known', 'labels' => []],
            'addedLater' => ['anything' => true],
        ]]));

        self::assertEquals((object) [
            'resourceId' => $aggregate->toBase32(),
            'details' => (object) ['reason' => 'Known', 'labels' => []],
        ], $event->data);
    }

    public function testAnEventOfATypeWithoutAHandlerIsOnlyNamed(): void
    {
        self::assertSame('audit.sample.archived.v1', $this->decoder->decode(Samples::record(0, changes: ['type' => 'audit.sample.archived.v1', 'tenant' => 'not checked'])));
    }

    #[TestWith(['not json', 'json'])]
    #[TestWith(['', 'json'])]
    #[TestWith(['"a string"', 'json'])]
    #[TestWith(['[1, 2]', 'json'])]
    #[TestWith(['{"id": "01KCD8VHCX3R41VM4NG9Y87DDP"}', 'type'])]
    #[TestWith(['{"type": 7}', 'type'])]
    public function testAValueThatIsNoJsonObjectWithATypeIsUndecodable(string $value, string $check): void
    {
        try {
            $this->decoder->decode(Samples::raw(0, $value));
            self::fail('The decoder accepted ' . $value);
        } catch (InvalidRecord $invalid) {
            self::assertSame(DeadLetterReason::Undecodable, $invalid->reason);
            self::assertSame($check, $invalid->check);
        }
    }

    #[TestWith(['tenant', null])]
    #[TestWith(['traceparent', '00-00000000000000000000000000000000-00f067aa0ba902b7-01'])]
    #[TestWith(['aggregateversion', 0])]
    #[TestWith(['extension', 'an attribute the envelope does not know'])]
    public function testAnEventTheSchemaRefusesIsSchemaInvalid(string $attribute, mixed $value): void
    {
        $event = Samples::event();
        if (null === $value) {
            unset($event[$attribute]);
        } else {
            $event[$attribute] = $value;
        }
        try {
            $this->decoder->decode(Samples::raw(0, json_encode($event, JSON_THROW_ON_ERROR)));
            self::fail('The decoder accepted an event with ' . $attribute);
        } catch (InvalidRecord $invalid) {
            self::assertSame(DeadLetterReason::SchemaInvalid, $invalid->reason);
            self::assertSame('schema', $invalid->check);
            self::assertStringStartsWith('The event is no valid audit.sample.recorded.v1: ', $invalid->getMessage());
        }
    }

    private function decode(Record $record): ConsumedEvent
    {
        $event = $this->decoder->decode($record);
        self::assertInstanceOf(ConsumedEvent::class, $event);

        return $event;
    }
}
