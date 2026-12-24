<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\AuditLog;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use GardenManager\Audit\AuditLog\Application\Command\RecordAuditEntryCommandHandler;
use GardenManager\Audit\AuditLog\Domain\Entity\AuditEntry;
use GardenManager\Audit\AuditLog\Domain\Exception\AuditEntryAlreadyRecorded;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\AccessDeniedHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\AuditEventEntries;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\AuthenticationHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\DataChangedHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\PermissionChangedHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\ResourceReadHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Persistence\DoctrineAuditEntryRepository;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditEvents;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditLogTables;
use GardenManager\Platform\Messaging\Consumer\ConsumeCommand;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\DeadLetterReason;
use GardenManager\Platform\Messaging\Consumer\EventDecoder;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\Consumer\EventProcessor;
use GardenManager\Platform\Messaging\Consumer\InvalidRecord;
use GardenManager\Platform\Messaging\Consumer\ProcessOutcome;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Uid\Ulid;

/**
 * The audit events of data changes through the consumer runtime of the audit service, from the record to the entry, on
 * the test database.
 */
#[CoversClass(DataChangedHandler::class)]
#[CoversClass(AuditEventEntries::class)]
#[CoversClass(RecordAuditEntryCommandHandler::class)]
#[CoversClass(AuditEntry::class)]
#[CoversClass(DoctrineAuditEntryRepository::class)]
#[CoversClass(AuditEntryAlreadyRecorded::class)]
final class DataChangedHandlerTest extends KernelTestCase
{
    public function testAnEventBecomesOneEntryOfItsTenantWithTheTraceOfItsRequest(): void
    {
        $event = AuditEvents::event();
        $id = Ulid::fromString(self::text($event, 'id'));
        $tenant = Ulid::fromString(self::text($event, 'tenant'));

        self::assertSame(ProcessOutcome::Handled, $this->consume($event));

        $entry = AuditLogTables::entryOf($id);
        self::assertSame($tenant->toRfc4122(), $entry['tenant_id']);
        self::assertSame($id->toRfc4122(), $entry['source_event_id']);
        self::assertSame(self::text($event, 'time'), $entry['occurred_at'] . 'Z');
        self::assertSame(AuditEvents::ACTOR, $entry['actor']);
        self::assertNull($entry['on_behalf_of']);
        self::assertSame('update', $entry['action']);
        self::assertSame('identity.tenant', $entry['resource_type']);
        self::assertSame($tenant->toRfc4122(), $entry['resource_id']);
        self::assertSame(['status' => 'active'], $entry['before_values']);
        self::assertSame(['status' => 'suspended'], $entry['after_values']);
        self::assertSame(AuditEvents::traceId($event), $entry['trace_id']);
        self::assertNotSame($entry['id'], $entry['source_event_id']);
        self::assertSame([$tenant->toRfc4122()], AuditLogTables::inboxOf($id));
    }

    public function testOnlyTheTenantOfAnEntrySeesIt(): void
    {
        $event = AuditEvents::event();
        $tenant = Ulid::fromString(self::text($event, 'tenant'));
        $this->consume($event);

        $source = Ulid::fromString(self::text($event, 'id'))->toRfc4122();
        self::assertSame([$source], $this->sourceEventsIn($tenant));
        self::assertSame([], $this->sourceEventsIn(new Ulid()));
    }

    public function testAnEventDeliveredAgainRecordsNoSecondEntry(): void
    {
        $event = AuditEvents::event();
        $id = Ulid::fromString(self::text($event, 'id'));

        self::assertSame([ProcessOutcome::Handled, ProcessOutcome::HeldByInbox, ProcessOutcome::HeldByInbox], [$this->consume($event), $this->consume($event, 1), $this->consume($event, 2)]);

        self::assertCount(1, AuditLogTables::entriesOf($id));
    }

    public function testAnEventTheInboxForgotIsProcessedBeforeAndClaimedInTheInboxAgain(): void
    {
        $event = AuditEvents::event();
        $id = Ulid::fromString(self::text($event, 'id'));
        $tenant = Ulid::fromString(self::text($event, 'tenant'))->toRfc4122();
        self::assertSame(ProcessOutcome::Handled, $this->consume($event));
        $entry = AuditLogTables::entryOf($id);
        AuditLogTables::forget($id);

        self::assertSame(ProcessOutcome::AlreadyProcessed, $this->consume($event, 1));

        self::assertSame([$entry], AuditLogTables::entriesOf($id));
        self::assertSame([$tenant], AuditLogTables::inboxOf($id));
        self::assertNull($this->service(TenantContext::class)->current());
        self::assertSame(ProcessOutcome::HeldByInbox, $this->consume($event, 2));
        self::assertSame([$entry], AuditLogTables::entriesOf($id));
    }

    public function testACreationAndADeletionRecordNoValuesOnTheirEmptySide(): void
    {
        $created = AuditEvents::event(['data' => ['action' => 'create', 'resourceType' => 'identity.membership', 'resourceId' => new Ulid()->toRfc4122(), 'before' => new stdClass(), 'after' => ['role' => 'owner', 'userId' => '41f00e5b-bb1e-517f-a24b-23cabd50aa4a']]]);
        $deleted = AuditEvents::event(['data' => ['action' => 'delete', 'resourceType' => 'identity.membership', 'resourceId' => new Ulid()->toRfc4122(), 'before' => ['role' => 'owner'], 'after' => new stdClass()]]);

        $this->consume($created);
        $this->consume($deleted);

        $creation = AuditLogTables::entryOf(Ulid::fromString(self::text($created, 'id')));
        self::assertSame('create', $creation['action']);
        self::assertNull($creation['before_values']);
        self::assertSame(['role' => 'owner', 'userId' => '41f00e5b-bb1e-517f-a24b-23cabd50aa4a'], $creation['after_values']);
        $deletion = AuditLogTables::entryOf(Ulid::fromString(self::text($deleted, 'id')));
        self::assertSame('delete', $deletion['action']);
        self::assertSame(['role' => 'owner'], $deletion['before_values']);
        self::assertNull($deletion['after_values']);
    }

    public function testAServiceActingForAUserIsTheActorAndTheUserIsRecordedBesideIt(): void
    {
        $event = AuditEvents::event(['actor' => AuditEvents::SERVICE, 'onbehalfof' => AuditEvents::ACTOR]);

        $this->consume($event);

        $entry = AuditLogTables::entryOf(Ulid::fromString(self::text($event, 'id')));
        self::assertSame(AuditEvents::SERVICE, $entry['actor']);
        self::assertSame(AuditEvents::ACTOR, $entry['on_behalf_of']);
    }

    public function testTheTimeOfTheChangeIsKeptAsItsInstantInTheMonthOfUtc(): void
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $event = AuditEvents::event(['time' => $now->setTimezone(new DateTimeZone('+14:00'))->format(DATE_RFC3339)]);

        $this->consume($event);

        self::assertSame($now->format('Y-m-d\TH:i:s'), AuditLogTables::entryOf(Ulid::fromString(self::text($event, 'id')))['occurred_at']);
    }

    public function testAnEventOfAMonthWithoutAPartitionFailsAndLeavesNothingBehind(): void
    {
        $event = AuditEvents::event(['time' => '2001-01-01T00:00:00Z']);
        $id = Ulid::fromString(self::text($event, 'id'));

        try {
            $this->consume($event);
            self::fail('An entry of a month without a partition was recorded.');
        } catch (DriverException $exception) {
            self::assertSame('23514', $exception->getSQLState());
        }

        self::assertSame([], AuditLogTables::entriesOf($id));
        self::assertSame([], AuditLogTables::inboxOf($id));
        self::assertNull($this->service(TenantContext::class)->current());
    }

    public function testAnAuditEventWithoutATimeIsSchemaInvalid(): void
    {
        try {
            $this->service(EventDecoder::class)->decode(AuditEvents::record(AuditEvents::event(['time' => null])));
            self::fail('The decoder accepted an audit event without a time.');
        } catch (InvalidRecord $invalid) {
            self::assertSame(DeadLetterReason::SchemaInvalid, $invalid->reason);
        }
    }

    public function testTheConsumerReadsTheAuditTopicAndHandsEachTypeToItsHandler(): void
    {
        $kernel = self::bootKernel();
        $handlers = $this->service(EventHandlers::class);

        self::assertInstanceOf(DataChangedHandler::class, $handlers->for(DataChangedHandler::TYPE));
        self::assertInstanceOf(AccessDeniedHandler::class, $handlers->for(AccessDeniedHandler::TYPE));
        self::assertInstanceOf(PermissionChangedHandler::class, $handlers->for(PermissionChangedHandler::TYPE));
        self::assertInstanceOf(ResourceReadHandler::class, $handlers->for(ResourceReadHandler::TYPE));
        self::assertInstanceOf(AuthenticationHandler::class, $handlers->for(AuthenticationHandler::TYPE));
        self::assertInstanceOf(DataChangedHandler::class, $handlers->for(DataChangedHandler::CELL_TYPE));
        self::assertInstanceOf(AccessDeniedHandler::class, $handlers->for(AccessDeniedHandler::CELL_TYPE));
        self::assertInstanceOf(PermissionChangedHandler::class, $handlers->for(PermissionChangedHandler::CELL_TYPE));
        self::assertInstanceOf(ResourceReadHandler::class, $handlers->for(ResourceReadHandler::CELL_TYPE));
        self::assertInstanceOf(AuthenticationHandler::class, $handlers->for(AuthenticationHandler::CELL_TYPE));
        self::assertCount(10, $handlers->types());
        self::assertInstanceOf(LazyCommand::class, new Application($kernel)->find(ConsumeCommand::NAME));
    }

    /**
     * Decodes the event of the record and processes it as the consumer does.
     *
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
     * The source events of the entries the tenant connection shows inside the tenant.
     *
     * @return list<mixed>
     */
    private function sourceEventsIn(Ulid $tenant): array
    {
        $context = $this->service(TenantContext::class);
        $context->enter($tenant);
        try {
            $connection = $this->service(Connection::class);

            return $this->service(TenantTransaction::class)->run(static fn(): array => $connection->fetchFirstColumn('SELECT source_event_id FROM audit_entry'));
        } finally {
            $context->reset();
        }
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
