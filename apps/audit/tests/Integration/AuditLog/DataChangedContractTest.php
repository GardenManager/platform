<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\AuditLog;

use DateTimeImmutable;
use DateTimeZone;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\DataChangedHandler;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditEvents;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditLogTables;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventDecoder;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\Consumer\EventProcessor;
use GardenManager\Platform\Messaging\Consumer\ProcessOutcome;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * The consumer side of the contract of audit.data.changed.v1: the example of the contracts, and the creation, the
 * deletion and the change by a service for a user derived from it, through the decoder and the handler of the audit
 * service into the audit log.
 */
#[CoversClass(DataChangedHandler::class)]
final class DataChangedContractTest extends KernelTestCase
{
    private ?string $partition = null;

    protected function setUp(): void
    {
        $this->partition = AuditLogTables::createPartition(new DateTimeImmutable(self::text(AuditEvents::example(), 'time')));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (null !== $this->partition) {
            AuditLogTables::dropPartition($this->partition);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function events(): iterable
    {
        $example = AuditEvents::example();
        $data = is_array($example['data'] ?? null) ? $example['data'] : throw new RuntimeException('The example has no data.');

        yield 'the example' => [$example];
        yield 'a creation' => [[
            ...$example,
            'id' => new Ulid()->toBase32(),
            'data' => [...$data, 'action' => 'create', 'before' => new stdClass(), 'after' => ['name' => '[masked]', 'status' => 'provisioning']],
        ]];
        yield 'a deletion' => [[
            ...$example,
            'id' => new Ulid()->toBase32(),
            'data' => [...$data, 'action' => 'delete', 'before' => ['status' => 'suspended'], 'after' => new stdClass()],
        ]];
        yield 'a change by a service for a user' => [[
            ...$example,
            'id' => new Ulid()->toBase32(),
            'actor' => AuditEvents::SERVICE,
            'onbehalfof' => AuditEvents::ACTOR,
        ]];
    }

    /**
     * @param array<string, mixed> $event
     */
    #[DataProvider('events')]
    public function testTheHandlerRecordsTheEventAsTheEntryOfItsTenant(array $event): void
    {
        AuditEvents::assertValid($event);
        $id = Ulid::fromString(self::text($event, 'id'));
        $data = $event['data'] ?? null;
        self::assertIsArray($data);

        $consumed = $this->service(EventDecoder::class)->decode(AuditEvents::record($event));
        self::assertInstanceOf(ConsumedEvent::class, $consumed);
        $handler = $this->service(EventHandlers::class)->for($consumed->type);
        self::assertInstanceOf(EventHandler::class, $handler);
        self::assertSame(ProcessOutcome::Handled, $this->service(EventProcessor::class)->process($consumed, $handler));

        $entry = AuditLogTables::entryOf($id);
        self::assertSame(Ulid::fromString(self::text($event, 'tenant'))->toRfc4122(), $entry['tenant_id']);
        self::assertSame($id->toRfc4122(), $entry['source_event_id']);
        self::assertSame(new DateTimeImmutable(self::text($event, 'time'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'), $entry['occurred_at']);
        self::assertSame($event['actor'] ?? null, $entry['actor']);
        self::assertSame($event['onbehalfof'] ?? null, $entry['on_behalf_of']);
        self::assertSame($data['action'] ?? null, $entry['action']);
        self::assertSame($data['resourceType'] ?? null, $entry['resource_type']);
        self::assertSame($data['resourceId'] ?? null, $entry['resource_id']);
        self::assertSame(self::values($data['before'] ?? null), $entry['before_values']);
        self::assertSame(self::values($data['after'] ?? null), $entry['after_values']);
        self::assertSame(AuditEvents::traceId($event), $entry['trace_id']);
    }

    /**
     * The values an entry holds of the before or after of an event: none when it is empty.
     *
     * @return array<mixed>|null
     */
    private static function values(mixed $values): ?array
    {
        $values = $values instanceof stdClass ? get_object_vars($values) : $values;
        self::assertIsArray($values);

        return [] === $values ? null : $values;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function text(array $values, string $name): string
    {
        $value = $values[$name] ?? null;
        self::assertIsString($value);

        return $value;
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
