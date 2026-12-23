<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\AuditLog;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\AccessDeniedHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\AuditEventEntries;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\AuthorizationObject;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\PermissionChangedHandler;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditEvents;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditLogTables;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventDecoder;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\Consumer\EventProcessor;
use GardenManager\Platform\Messaging\Consumer\ProcessOutcome;
use GardenManager\Platform\Messaging\Consumer\UnprocessableEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * The consumer side of the contracts of audit.access.denied.v1 and audit.permission.changed.v1: their examples and the
 * events derived from them, through the decoder and the handlers of the audit service, each one entry of its tenant
 * whose resource is the object of the authorization model.
 */
#[CoversClass(AccessDeniedHandler::class)]
#[CoversClass(PermissionChangedHandler::class)]
#[CoversClass(AuditEventEntries::class)]
#[CoversClass(AuthorizationObject::class)]
final class AccessAuditContractTest extends KernelTestCase
{
    /** @var list<string> */
    private array $partitions = [];

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->partitions as $partition) {
            AuditLogTables::dropPartition($partition);
        }
        $this->partitions = [];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, array<string, mixed>|null, array<string, mixed>|null}>
     */
    public static function events(): iterable
    {
        $denied = AuditEvents::example(AccessDeniedHandler::TYPE);
        $deniedData = self::data($denied);
        $changed = AuditEvents::example(PermissionChangedHandler::TYPE);
        $changedData = self::data($changed);
        $relation = ['subject' => $changedData['subject'] ?? null, 'relation' => $changedData['relation'] ?? null];

        yield 'the example of a denied request' => [$denied, 'access-denied', null, array_diff_key($deniedData, ['object' => true])];
        yield 'a refusal of the membership gate' => [
            [...$denied, 'id' => new Ulid()->toBase32(), 'data' => ['permission' => 'can_view_tenant', 'object' => $deniedData['object'] ?? null, 'deniedBy' => 'membership-gate', 'route' => 'tenant_show']],
            'access-denied',
            null,
            ['permission' => 'can_view_tenant', 'deniedBy' => 'membership-gate', 'route' => 'tenant_show'],
        ];
        yield 'the example of a grant' => [$changed, 'grant', null, $relation];
        $assignees = sprintf('role:%s/%s#assignee', self::text($changed, 'tenant'), new Ulid());
        yield 'a permission of a role' => [
            [...$changed, 'id' => new Ulid()->toBase32(), 'data' => [...$changedData, 'subject' => $assignees, 'relation' => 'can_manage_roles']],
            'grant',
            null,
            ['subject' => $assignees, 'relation' => 'can_manage_roles'],
        ];
        yield 'a member of a group' => [
            [...$changed, 'id' => new Ulid()->toBase32(), 'data' => [...$changedData, 'relation' => 'member', 'object' => sprintf('group:%s/%s', self::text($changed, 'tenant'), new Ulid())]],
            'grant',
            null,
            ['subject' => $changedData['subject'] ?? null, 'relation' => 'member'],
        ];
        yield 'a member whom the service identity took out of a group' => [
            [...$changed, 'id' => new Ulid()->toBase32(), 'actor' => 'service:identity', 'data' => [...$changedData, 'change' => 'revoke', 'relation' => 'member', 'object' => sprintf('group:%s/%s', self::text($changed, 'tenant'), new Ulid())]],
            'revoke',
            ['subject' => $changedData['subject'] ?? null, 'relation' => 'member'],
            null,
        ];
        yield 'a revocation' => [[...$changed, 'id' => new Ulid()->toBase32(), 'data' => [...$changedData, 'change' => 'revoke']], 'revoke', $relation, null];
    }

    /**
     * @param array<string, mixed>      $event
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    #[DataProvider('events')]
    public function testTheHandlerRecordsTheEventAsTheEntryOfItsTenantOnTheObjectOfTheModel(array $event, string $action, ?array $before, ?array $after): void
    {
        AuditEvents::assertValid($event);
        $this->partitionOf($event);
        $id = Ulid::fromString(self::text($event, 'id'));
        self::assertSame(1, preg_match('/^([a-z_]+):(?:[0-7][0-9A-HJKMNP-TV-Z]{25}\/)?([0-7][0-9A-HJKMNP-TV-Z]{25})$/D', self::text(self::data($event), 'object'), $object));

        self::assertSame(ProcessOutcome::Handled, $this->consume($event));

        $entry = AuditLogTables::entryOf($id);
        self::assertSame(Ulid::fromString(self::text($event, 'tenant'))->toRfc4122(), $entry['tenant_id']);
        self::assertSame($event['actor'] ?? null, $entry['actor']);
        self::assertSame($action, $entry['action']);
        self::assertSame('identity.' . $object[1], $entry['resource_type']);
        self::assertSame(Ulid::fromString($object[2])->toRfc4122(), $entry['resource_id']);
        self::assertSame(self::sorted($before), self::sorted($entry['before_values']));
        self::assertSame(self::sorted($after), self::sorted($entry['after_values']));
        self::assertSame(AuditEvents::traceId($event), $entry['trace_id']);
    }

    public function testAnEventDeliveredAgainRecordsNoSecondEntry(): void
    {
        $event = [...AuditEvents::example(AccessDeniedHandler::TYPE), 'id' => new Ulid()->toBase32()];
        $this->partitionOf($event);

        self::assertSame([ProcessOutcome::Handled, ProcessOutcome::HeldByInbox], [$this->consume($event), $this->consume($event, 1)]);

        self::assertCount(1, AuditLogTables::entriesOf(Ulid::fromString(self::text($event, 'id'))));
    }

    public function testAnObjectOfATypeTheModelDoesNotDefineIsUnprocessable(): void
    {
        $example = AuditEvents::example(PermissionChangedHandler::TYPE);
        $event = [...$example, 'id' => new Ulid()->toBase32(), 'data' => [...self::data($example), 'object' => 'greenhouse:' . new Ulid()]];
        AuditEvents::assertValid($event);
        $consumed = $this->service(EventDecoder::class)->decode(AuditEvents::record($event));
        self::assertInstanceOf(ConsumedEvent::class, $consumed);

        $this->expectException(UnprocessableEvent::class);
        $this->expectExceptionMessageIsOrContains('its object greenhouse:');

        $this->service(PermissionChangedHandler::class)->handle($consumed);
    }

    /**
     * @param array<string, mixed> $event
     */
    private function consume(array $event, int $offset = 0): ProcessOutcome
    {
        $consumed = $this->service(EventDecoder::class)->decode(AuditEvents::record($event, $offset));
        self::assertInstanceOf(ConsumedEvent::class, $consumed);
        $handler = $this->service(EventHandlers::class)->for($consumed->type);
        self::assertInstanceOf(EventHandler::class, $handler);

        return $this->service(EventProcessor::class)->process($consumed, $handler);
    }

    /**
     * @param array<string, mixed> $event
     */
    private function partitionOf(array $event): void
    {
        $partition = AuditLogTables::createPartition(new DateTimeImmutable(self::text($event, 'time')));
        if (null !== $partition) {
            $this->partitions[] = $partition;
        }
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    private static function data(array $event): array
    {
        $data = $event['data'] ?? null;
        if (!is_array($data)) {
            throw new RuntimeException('The event has no data.');
        }
        $keyed = [];
        foreach ($data as $field => $value) {
            $keyed[(string) $field] = $value;
        }

        return $keyed;
    }

    /**
     * The values by field in the order of their names, as jsonb keeps them in an order of its own.
     *
     * @param array<mixed>|null $values
     *
     * @return array<mixed>|null
     */
    private static function sorted(?array $values): ?array
    {
        if (null !== $values) {
            ksort($values);
        }

        return $values;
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
