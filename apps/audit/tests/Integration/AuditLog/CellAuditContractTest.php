<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\AuditLog;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Domain\Entity\CellAuditEntry;
use GardenManager\Audit\AuditLog\Domain\Enum\PartitionedLog;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\AccessDeniedHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\AuditEventEntries;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\AuthenticationHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\DataChangedHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\PermissionChangedHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\ResourceReadHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Persistence\DoctrineCellAuditEntryRepository;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditEvents;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditLogTables;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\DeadLetterReason;
use GardenManager\Platform\Messaging\Consumer\EventDecoder;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\Consumer\EventProcessor;
use GardenManager\Platform\Messaging\Consumer\InvalidRecord;
use GardenManager\Platform\Messaging\Consumer\ProcessOutcome;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * The consumer side of the contracts of the audit events of the cell: the example of each type through the decoder and
 * its handler, one entry of the log of the cell and none of a tenant.
 */
#[CoversClass(AuditEventEntries::class)]
#[CoversClass(CellAuditEntry::class)]
#[CoversClass(DoctrineCellAuditEntryRepository::class)]
final class CellAuditContractTest extends KernelTestCase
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
     * @return iterable<string, array{string, string, string, string|null, array<string, mixed>|null, array<string, mixed>|null}>
     */
    public static function types(): iterable
    {
        $organization = Ulid::fromString('01KCD8MPQJBE4YJ8JPWBRPVT1Z')->toRfc4122();
        yield 'a data change' => [DataChangedHandler::CELL_TYPE, 'create', 'identity.organization', '019b1a8a-5af2-5b89-e922-56e2f16de83f', null, ['name' => '[masked]', 'createdAt' => '2026-12-24T10:30:15+00:00', 'personalPrincipalId' => null]];
        yield 'a denied request' => [AccessDeniedHandler::CELL_TYPE, 'access-denied', 'identity.organization', $organization, null, ['permission' => 'can_create_tenant', 'deniedBy' => 'permission', 'route' => 'create_tenant', 'messageClass' => 'GardenManager\Identity\Tenancy\Application\Command\CreateTenantCommand']];
        yield 'a grant' => [PermissionChangedHandler::CELL_TYPE, 'grant', 'identity.organization', $organization, null, ['subject' => 'user:5c2f8e1a-3b4d-5e6f-9a7b-8c9d0e1f2a3b', 'relation' => 'admin']];
        yield 'a login' => [AuthenticationHandler::CELL_TYPE, 'login', 'identity.user', '41f00e5b-bb1e-517f-a24b-23cabd50aa4a', null, null];
        yield 'a read' => [ResourceReadHandler::CELL_TYPE, 'sensitive-read', 'audit.cell-entry', null, null, ['route' => 'cell_audit_entries', 'filter' => ['kind' => 'change'], 'count' => 1, 'ids' => ['019b1a8a-5af2-5b89-e922-56e2f16de83f']]];
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    #[DataProvider('types')]
    public function testTheExampleOfEachTypeIsOneEntryOfTheCell(string $type, string $action, string $resourceType, ?string $resourceId, ?array $before, ?array $after): void
    {
        $event = $this->event($type);
        $id = Ulid::fromString(self::text($event, 'id'));

        self::assertSame(ProcessOutcome::Handled, $this->consume($event));
        self::assertSame(ProcessOutcome::HeldByInbox, $this->consume($event, 1));

        $entry = AuditLogTables::entryOf($id, PartitionedLog::Cell);
        self::assertSame([null, $event['actor'] ?? null, $action, $resourceType, $resourceId, AuditEvents::traceId($event)], [$entry['tenant_id'], $entry['actor'], $entry['action'], $entry['resource_type'], $entry['resource_id'], $entry['trace_id']]);
        self::assertSame(new DateTimeImmutable(self::text($event, 'time'))->getTimestamp(), new DateTimeImmutable($entry['occurred_at'] . 'Z')->getTimestamp());
        self::assertEquals([$before, $after], [$entry['before_values'], $entry['after_values']]);
        self::assertSame([null], AuditLogTables::inboxOf($id));
        self::assertSame([], AuditLogTables::entriesOf($id), 'No tenant has it.');
    }

    public function testALogoutIsAnEntryOfTheUserToo(): void
    {
        $event = $this->event(AuthenticationHandler::CELL_TYPE);
        self::assertIsArray($event['data'] ?? null);
        $event['data']['action'] = 'logout';

        self::assertSame(ProcessOutcome::Handled, $this->consume($event));

        $entry = AuditLogTables::entryOf(Ulid::fromString(self::text($event, 'id')), PartitionedLog::Cell);
        self::assertSame(['logout', 'identity.user', $event['data']['userId'] ?? null], [$entry['action'], $entry['resource_type'], $entry['resource_id']]);
    }

    public function testAnEventTheInboxForgotIsProcessedBefore(): void
    {
        $event = $this->event(DataChangedHandler::CELL_TYPE);
        $id = Ulid::fromString(self::text($event, 'id'));
        $this->consume($event);
        $entry = AuditLogTables::entryOf($id, PartitionedLog::Cell);
        AuditLogTables::forget($id);

        self::assertSame(ProcessOutcome::AlreadyProcessed, $this->consume($event, 1));

        self::assertSame([$entry], AuditLogTables::entriesOf($id, PartitionedLog::Cell));
        self::assertSame([null], AuditLogTables::inboxOf($id));
    }

    public function testATypeOfTheCellWithATenantAndOneOfATenantWithoutItAreSchemaInvalid(): void
    {
        $withTenant = [...$this->event(DataChangedHandler::CELL_TYPE), 'tenant' => new Ulid()->toBase32()];
        $withoutTenant = AuditEvents::event(['tenant' => null]);

        foreach ([$withTenant, $withoutTenant] as $event) {
            try {
                self::service(EventDecoder::class)->decode(AuditEvents::record($event));
                self::fail('The decoder accepted the event.');
            } catch (InvalidRecord $invalid) {
                self::assertSame(DeadLetterReason::SchemaInvalid, $invalid->reason);
            }
        }
    }

    /**
     * The example of the type as an event of its own, whose month has a partition.
     *
     * @return array<string, mixed>
     */
    private function event(string $type): array
    {
        $event = [...AuditEvents::example($type), 'id' => new Ulid()->toBase32()];
        if (is_array($event['data'] ?? null) && [] === ($event['data']['before'] ?? null)) {
            $event['data']['before'] = new stdClass();
        }
        AuditEvents::assertValid($event);
        $partition = AuditLogTables::createPartition(new DateTimeImmutable(self::text($event, 'time')), PartitionedLog::Cell);
        if (null !== $partition) {
            $this->partitions[] = $partition;
        }

        return $event;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function consume(array $event, int $offset = 0): ProcessOutcome
    {
        $consumed = self::service(EventDecoder::class)->decode(AuditEvents::record($event, $offset));
        self::assertInstanceOf(ConsumedEvent::class, $consumed);
        $handler = self::service(EventHandlers::class)->for($consumed->type);
        self::assertInstanceOf(EventHandler::class, $handler);

        return self::service(EventProcessor::class)->process($consumed, $handler);
    }

    /**
     * @param array<string, mixed> $event
     */
    private static function text(array $event, string $name): string
    {
        self::assertIsString($event[$name] ?? null);

        return $event[$name];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
