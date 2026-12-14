<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Integration\Testing;

use GardenManager\Platform\Messaging\Testing\EventContract;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

#[CoversClass(EventContract::class)]
final class EventContractTest extends TestCase
{
    private EventContract $contract;

    protected function setUp(): void
    {
        $this->contract = new EventContract(dirname(__DIR__, 5) . '/contracts/events', 'audit.sample.recorded.v1');
    }

    /** @return iterable<array{string}> */
    public static function requiredFields(): iterable
    {
        foreach (['specversion', 'id', 'type', 'source', 'subject', 'tenant', 'actor', 'aggregateversion', 'traceparent', 'data'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('requiredFields')]
    public function testMissingAttributeFails(string $name): void
    {
        $event = $this->contract->example();
        unset($event->{$name});
        $this->expectException(InvalidArgumentException::class);
        $this->contract->assertProduced($event);
    }

    /** @return iterable<array{string, mixed}> */
    public static function invalidFields(): iterable
    {
        yield ['tenant', null];
        yield ['tenant', 'not-an-id'];
        yield ['actor', 'user:alice'];
        yield ['onbehalfof', 'user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a'];
        yield ['on_behalf_of', 'user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a'];
        yield ['aggregateversion', 0];
        yield ['time', '2026-12-14T12:00:00'];
        yield ['traceparent', '00-00000000000000000000000000000000-00f067aa0ba902b7-01'];
        yield ['traceparent', '00-4bf92f3577b34da6a3ce929d0e0e4736-0000000000000000-01'];
        yield ['type', 'audit.sample.recorded.v2'];
        yield ['data', new stdClass()];
    }

    #[DataProvider('invalidFields')]
    public function testConsumerValidatesBeforeCallingTheHandler(string $name, mixed $value): void
    {
        $event = $this->contract->example();
        $event->{$name} = $value;
        $this->expectException(InvalidArgumentException::class);
        $this->contract->consume($event, static fn() => self::fail('Invalid event reached the handler'));
    }

    public function testProducerRejectsTimeWithoutAnOffset(): void
    {
        $event = $this->contract->example();
        $event->time = '2026-12-14T12:00:00';
        $this->expectException(InvalidArgumentException::class);
        $this->contract->assertProduced($event);
    }

    public function testTimeIsOptionalAndAcceptsUtcOrAnExplicitOffset(): void
    {
        $event = $this->contract->example();
        unset($event->time);
        $this->contract->consume($event, static fn(stdClass $received) => self::assertObjectNotHasProperty('time', $received));
        foreach (['2026-12-14T12:00:00Z', '2026-12-14T13:00:00+01:00'] as $time) {
            $event->time = $time;
            $this->contract->consume($event, static fn(stdClass $received) => self::assertSame($time, $received->time));
        }
    }

    public function testServiceCanActOnBehalfOfAUser(): void
    {
        $event = $this->contract->example();
        $event->onbehalfof = $event->actor;
        $event->actor = 'service:identity';
        $this->contract->consume($event, static function (stdClass $received) use ($event): void {
            self::assertEquals($event, $received);
        });
    }

    public function testProducerRejectsAnUndeclaredFieldEmittedByAHandler(): void
    {
        $field = self::undeclaredField();
        $handle = static function (stdClass $event, callable $emit) use ($field): void {
            self::assertInstanceOf(stdClass::class, $event->data);
            $event->data->{$field} = 'forbidden';
            $emit($event);
        };
        $event = $this->contract->example();
        $this->expectException(InvalidArgumentException::class);
        $handle($event, $this->contract->assertProduced(...));
    }

    public function testOlderConsumerSeesOnlyItsOwnDataFields(): void
    {
        $example = $this->contract->example();
        $event = $this->contract->example();
        $data = $event->data;
        self::assertInstanceOf(stdClass::class, $data);
        $field = self::undeclaredField();
        $data->{$field} = true;
        $this->contract->consume($event, static function (stdClass $received) use ($example): void {
            self::assertEquals($example, $received);
        });
        self::assertSame($data, $event->data);
        self::assertTrue($data->{$field});
    }

    private static function undeclaredField(): string
    {
        $json = file_get_contents(dirname(__DIR__, 5) . '/contracts/events/audit/audit.sample.recorded.v1.schema.json');
        self::assertIsString($json);
        $schema = json_decode($json, flags: JSON_THROW_ON_ERROR);
        foreach (['properties', 'data', 'properties'] as $name) {
            self::assertInstanceOf(stdClass::class, $schema);
            $schema = $schema->{$name};
        }
        self::assertInstanceOf(stdClass::class, $schema);
        $field = 'newOptionalField';
        while (property_exists($schema, $field)) {
            $field .= 'X';
        }

        return $field;
    }
}
