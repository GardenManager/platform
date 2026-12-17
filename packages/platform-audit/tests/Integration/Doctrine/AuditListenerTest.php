<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Integration\Doctrine;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Platform\Audit\AuditEmitter;
use GardenManager\Platform\Audit\Doctrine\AuditedEntity;
use GardenManager\Platform\Audit\Doctrine\AuditListener;
use GardenManager\Platform\Audit\Doctrine\PendingChange;
use GardenManager\Platform\Audit\Messenger\FlushInCommand;
use GardenManager\Platform\Audit\Testing\CommandFlush;
use GardenManager\Platform\Audit\Tests\Fixture\AuditKernel;
use GardenManager\Platform\Audit\Tests\Fixture\Command\ChangeBed;
use GardenManager\Platform\Audit\Tests\Fixture\Command\PlantBed;
use GardenManager\Platform\Audit\Tests\Fixture\Command\RecordReading;
use GardenManager\Platform\Audit\Tests\Fixture\Command\RemoveBed;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Allotment;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Annotation;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Bed;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\BedStatus;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Garden;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Reading;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Seedling;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Shed;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\TaggedPlot;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Tray;
use GardenManager\Platform\Audit\Tests\Fixture\Tables;
use GardenManager\Platform\Audit\Values;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Messaging\Outbox\EventTooLarge;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use LogicException;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\ScopeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Commands of a service on PostgreSQL that create, change and delete the audited beds: each change is one audit event in
 * the outbox, in the transaction of its command, valid against its contract.
 */
#[CoversClass(AuditListener::class)]
#[CoversClass(AuditedEntity::class)]
#[CoversClass(AuditEmitter::class)]
#[CoversClass(PendingChange::class)]
#[CoversClass(FlushInCommand::class)]
#[CoversClass(Values::class)]
final class AuditListenerTest extends KernelTestCase
{
    private const string TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string SPAN = '00f067aa0ba902b7';
    private const string PLANTED_AT = '2026-12-15 10:30:00+01:00';

    private Ulid $tenantId;
    private Ulid $gardenId;
    private Ulid $otherGardenId;
    private Principal $principal;
    private ?ScopeInterface $span = null;

    protected function setUp(): void
    {
        Tables::create();
        $this->tenantId = new Ulid();
        $this->gardenId = new Ulid();
        $this->otherGardenId = new Ulid();
        $this->principal = Principal::user(Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), 'alice'));
        $system = Tables::system();
        try {
            foreach ([$this->gardenId, $this->otherGardenId] as $garden) {
                $system->insert('audit_garden', ['id' => $garden->toRfc4122(), 'name' => 'Riverside']);
            }
        } finally {
            $system->close();
        }
        $this->allotment($this->tenantId);
        $this->span = Span::wrap(SpanContext::create(self::TRACE, self::SPAN, TraceFlags::SAMPLED))->activate();
    }

    protected function tearDown(): void
    {
        $this->span?->detach();
        $this->span = null;
        parent::tearDown();
    }

    public function testACreationRecordsEveryAuditedFieldAfterAndNothingBefore(): void
    {
        $bedId = new Ulid();
        $gardener = Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), 'bob');
        $this->dispatch($this->plant($bedId, gardenerId: $gardener, notes: 'Raised', label: 'Behind the shed', lockCode: '4711'));

        $events = $this->events();
        self::assertCount(1, $events);
        $row = $events[0];
        self::assertSame([AuditEmitter::TYPE, 'audit.events.v1', 'data', 1, $this->tenantId->toRfc4122()], [$row['type'], $row['topic'], $row['aggregatetype'], $row['aggregate_version'], $row['tenant_id']]);
        $event = $row['event'];
        self::assertSame($this->tenantId->toBase32(), $event->tenant);
        self::assertSame((string) $this->principal, $event->actor);
        self::assertSame('00-' . self::TRACE . '-' . self::SPAN . '-01', $event->traceparent);
        self::assertSame($row['aggregateid'], $event->subject);
        self::assertNotSame($bedId->toRfc4122(), $event->subject);
        self::assertEquals((object) [
            'action' => 'create',
            'resourceType' => 'garden.bed',
            'resourceId' => $bedId->toRfc4122(),
            'before' => new stdClass(),
            'after' => (object) [
                'name' => 'North bed',
                'status' => 'planted',
                'plantedAt' => '2026-12-15T09:30:00+00:00',
                'gardenerId' => $gardener->toRfc4122(),
                'notes' => 'Raised',
                'label' => AuditEmitter::MASKED,
                'contactEmail' => null,
                'garden' => $this->gardenId->toBase32(),
            ],
        ], $row['data']);
        new EventContract(dirname(__DIR__, 5) . '/contracts/events', AuditEmitter::TYPE)->assertProduced($event);
    }

    public function testAnUpdateRecordsOnlyTheChangedFieldsBeforeAndAfter(): void
    {
        $bedId = new Ulid();
        $this->dispatch($this->plant($bedId));

        $this->dispatch(new ChangeBed($this->principal, $this->tenantId, $bedId, name: 'South bed'));
        $this->dispatch(new ChangeBed($this->principal, $this->tenantId, $bedId, status: BedStatus::Fallow, gardenId: $this->otherGardenId, label: 'By the gate'));

        $events = $this->events();
        self::assertCount(3, $events);
        self::assertEquals((object) [
            'action' => 'update',
            'resourceType' => 'garden.bed',
            'resourceId' => $bedId->toRfc4122(),
            'before' => (object) ['name' => 'North bed'],
            'after' => (object) ['name' => 'South bed'],
        ], $events[1]['data']);
        self::assertEquals((object) ['status' => 'planted', 'label' => null, 'garden' => $this->gardenId->toBase32()], $events[2]['data']->before);
        self::assertEquals((object) ['status' => 'fallow', 'label' => AuditEmitter::MASKED, 'garden' => $this->otherGardenId->toBase32()], $events[2]['data']->after);
        foreach ($events as $event) {
            new EventContract(dirname(__DIR__, 5) . '/contracts/events', AuditEmitter::TYPE)->assertProduced($event['event']);
        }
    }

    public function testAChangeOfAMaskedFieldShowsThatItChangedButNotItsValues(): void
    {
        $bedId = new Ulid();
        $this->dispatch($this->plant($bedId, label: 'Quince corner'));

        $this->dispatch(new ChangeBed($this->principal, $this->tenantId, $bedId, label: 'Pond side'));

        $events = $this->events();
        self::assertCount(2, $events);
        self::assertEquals((object) ['label' => AuditEmitter::MASKED], $events[1]['data']->before);
        self::assertEquals((object) ['label' => AuditEmitter::MASKED], $events[1]['data']->after);
        self::assertStringNotContainsString('Quince', $events[1]['payload']);
        self::assertStringNotContainsString('Pond', $events[1]['payload']);
    }

    public function testAnExcludedFieldNeverAppearsAndAChangeOfItAloneRecordsNothing(): void
    {
        $bedId = new Ulid();
        $this->dispatch($this->plant($bedId, lockCode: '4711'));

        $this->dispatch(new ChangeBed($this->principal, $this->tenantId, $bedId, lockCode: '0815'));
        $this->dispatch(new RemoveBed($this->principal, $this->tenantId, $bedId));

        $events = $this->events();
        self::assertSame(['create', 'delete'], array_map(static fn(array $event): mixed => $event['data']->action, $events));
        foreach ($events as $event) {
            self::assertStringNotContainsString('lockCode', $event['payload']);
            self::assertStringNotContainsString('4711', $event['payload']);
            self::assertStringNotContainsString('0815', $event['payload']);
        }
    }

    public function testAFieldThatMayHoldAnEmailAddressIsRecordedMaskedOrEmpty(): void
    {
        $bedId = new Ulid();
        $this->dispatch($this->plant($bedId));
        $this->dispatch(new ChangeBed($this->principal, $this->tenantId, $bedId, contactEmail: 'jo@example.com'));
        $this->dispatch(new ChangeBed($this->principal, $this->tenantId, $bedId, contactEmail: 'kim@example.com'));

        $events = $this->events();
        self::assertCount(3, $events);
        $created = $events[0]['data']->after;
        self::assertInstanceOf(stdClass::class, $created);
        self::assertTrue(property_exists($created, 'contactEmail'));
        self::assertNull($created->contactEmail);
        self::assertEquals([(object) ['contactEmail' => null], (object) ['contactEmail' => AuditEmitter::MASKED]], [$events[1]['data']->before, $events[1]['data']->after]);
        self::assertEquals([(object) ['contactEmail' => AuditEmitter::MASKED], (object) ['contactEmail' => AuditEmitter::MASKED]], [$events[2]['data']->before, $events[2]['data']->after]);
        foreach ($events as $event) {
            self::assertStringNotContainsString('@', $event['payload']);
        }
    }

    public function testAnExcludedManyToManyIsNeitherRecordedNorRefused(): void
    {
        $bedId = new Ulid();
        $this->dispatch($this->plant($bedId));

        $this->dispatch(new ChangeBed($this->principal, $this->tenantId, $bedId, neighbourId: $this->otherGardenId));

        $events = $this->events();
        self::assertCount(1, $events);
        self::assertSame('create', $events[0]['data']->action);
        self::assertStringNotContainsString('neighbours', $events[0]['payload']);
        self::assertSame(1, $this->rows('audit_bed_neighbour'));
    }

    public function testAnOwningManyToManyThatIsNotExcludedFailsTheFlush(): void
    {
        $this->assertRefused('The audit records no many-to-many association, such as ' . TaggedPlot::class . '::$gardens; exclude it.', function (): void {
            $plot = new TaggedPlot(new Ulid(), $this->tenantId);
            $plot->gardens->add($this->entityManager()->getReference(Garden::class, $this->gardenId) ?? throw new LogicException('No such garden.'));
            $this->entityManager()->persist($plot);
        });
    }

    public function testAnAuditedEntityWithoutATenantFailsTheFlush(): void
    {
        $this->assertRefused('The audited entity ' . Shed::class . ' maps no tenant to the column tenant_id.', function (): void {
            $this->entityManager()->persist(new Shed(new Ulid()));
        });
    }

    public function testAnAuditedEntityWithTwoIdentifiersBesidesItsTenantFailsTheFlush(): void
    {
        $this->assertRefused('The audited entity ' . Reading::class . ' has more than one identifier besides its tenant.', function (): void {
            $this->entityManager()->persist(new Reading($this->tenantId, new Ulid(), new Ulid()));
        });
    }

    public function testAnAssociationToAnEntityKeyedByItsTenantAndAnIdIsRecordedByThatId(): void
    {
        [$bedId, $otherBedId, $trayId] = [$this->bed(), $this->bed(), $this->tray($this->tenantId)];
        $seedlingId = new Ulid();

        $this->flush(function () use ($seedlingId, $bedId): void {
            $this->entityManager()->persist(new Seedling($this->tenantId, $seedlingId, $this->allotmentReference($this->tenantId), $this->bedReference($this->tenantId, $bedId)));
        });
        $this->flush(function () use ($seedlingId, $otherBedId, $trayId): void {
            $seedling = $this->seedling($seedlingId);
            $seedling->bed = $this->bedReference($this->tenantId, $otherBedId);
            $seedling->tray = $this->trayOf($this->tenantId, $trayId);
        });
        $this->flush(function () use ($seedlingId): void {
            $this->entityManager()->remove($this->seedling($seedlingId));
        });

        $events = $this->events();
        self::assertCount(3, $events);
        self::assertSame(
            [['create', 'garden.seedling', $seedlingId->toRfc4122()], ['update', 'garden.seedling', $seedlingId->toRfc4122()], ['delete', 'garden.seedling', $seedlingId->toRfc4122()]],
            array_map(static fn(array $event): array => [$event['data']->action, $event['data']->resourceType, $event['data']->resourceId], $events),
        );
        self::assertEquals([new stdClass(), (object) ['bed' => $bedId->toBase32(), 'tray' => null]], [$events[0]['data']->before, $events[0]['data']->after]);
        self::assertEquals([(object) ['bed' => $bedId->toBase32(), 'tray' => null], (object) ['bed' => $otherBedId->toBase32(), 'tray' => $trayId->toBase32()]], [$events[1]['data']->before, $events[1]['data']->after]);
        self::assertEquals([(object) ['bed' => $otherBedId->toBase32(), 'tray' => $trayId->toBase32()], new stdClass()], [$events[2]['data']->before, $events[2]['data']->after]);
        foreach ($events as $event) {
            self::assertSame($this->tenantId->toBase32(), $event['event']->tenant);
            $data = json_encode($event['data'], JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString($this->tenantId->toBase32(), $data);
            self::assertStringNotContainsString($this->tenantId->toRfc4122(), $data);
            new EventContract(dirname(__DIR__, 5) . '/contracts/events', AuditEmitter::TYPE)->assertProduced($event['event']);
        }
    }

    public function testAnAssociationToAnEntityOfAnotherTenantFailsTheFlush(): void
    {
        $elsewhere = new Ulid();
        $this->allotment($elsewhere);
        [$bedId, $trayId] = [$this->bed(), $this->tray($elsewhere)];
        $message = static fn(string $field): string => 'The audit records an association to an entity of its own tenant only, and ' . Seedling::class . '::$' . $field . ' refers to another tenant.';
        $this->assertRefused($message('bed'), function () use ($elsewhere): void {
            $this->entityManager()->persist(new Seedling($this->tenantId, new Ulid(), $this->allotmentReference($this->tenantId), $this->bedReference($elsewhere, new Ulid())));
        });
        $this->assertRefused($message('tray'), function () use ($bedId, $elsewhere, $trayId): void {
            $this->entityManager()->persist(new Seedling($this->tenantId, new Ulid(), $this->allotmentReference($this->tenantId), $this->bedReference($this->tenantId, $bedId), $this->trayOf($elsewhere, $trayId)));
        });

        $seedlingId = new Ulid();
        $this->flush(function () use ($seedlingId, $bedId): void {
            $this->entityManager()->persist(new Seedling($this->tenantId, $seedlingId, $this->allotmentReference($this->tenantId), $this->bedReference($this->tenantId, $bedId)));
        });
        $this->assertRefused($message('tray'), function () use ($seedlingId, $elsewhere, $trayId): void {
            $this->seedling($seedlingId)->tray = $this->trayOf($elsewhere, $trayId);
        }, events: 1);
    }

    public function testAnEntityWhoseTenantIsAnAssociationRecordsItsAssociationsWithinThatTenant(): void
    {
        $bedId = $this->bed();
        $trayId = new Ulid();

        $this->flush(function () use ($trayId, $bedId): void {
            $this->entityManager()->persist(new Tray($this->allotmentReference($this->tenantId), $trayId, $this->bedReference($this->tenantId, $bedId)));
        });
        $this->assertRefused('The audit records an association to an entity of its own tenant only, and ' . Tray::class . '::$bed refers to another tenant.', function (): void {
            $this->entityManager()->persist(new Tray($this->allotmentReference($this->tenantId), new Ulid(), $this->bedReference(new Ulid(), new Ulid())));
        }, events: 1);

        $events = $this->events();
        self::assertCount(1, $events);
        self::assertSame($this->tenantId->toBase32(), $events[0]['event']->tenant);
        self::assertEquals((object) [
            'action' => 'create',
            'resourceType' => 'garden.tray',
            'resourceId' => $trayId->toRfc4122(),
            'before' => new stdClass(),
            'after' => (object) ['bed' => $bedId->toBase32()],
        ], $events[0]['data']);
    }

    public function testAnAssociationToAnEntityWithTwoIdentifiersBesidesItsTenantFailsTheFlushAlsoWithoutAValue(): void
    {
        $message = 'The audit records an association by the one identifier of its entity besides the tenant, which ' . Annotation::class . '::$reading has not; exclude it.';
        $this->assertRefused($message, function (): void {
            $reading = $this->entityManager()->getReference(Reading::class, ['tenantId' => $this->tenantId, 'sensorId' => new Ulid(), 'readingId' => new Ulid()]) ?? throw new LogicException('No such reading.');
            $this->entityManager()->persist(new Annotation($this->tenantId, new Ulid(), $reading));
        });
        $this->assertRefused($message, function (): void {
            $this->entityManager()->persist(new Annotation($this->tenantId, new Ulid()));
        });
    }

    public function testADeletionRecordsTheFieldsItHadBeforeAndNothingAfter(): void
    {
        $bedId = new Ulid();
        $this->dispatch($this->plant($bedId, notes: 'Raised'));
        $this->dispatch(new ChangeBed($this->principal, $this->tenantId, $bedId, name: 'South bed'));

        $this->dispatch(new RemoveBed($this->principal, $this->tenantId, $bedId));

        $events = $this->events();
        self::assertCount(3, $events);
        self::assertEquals((object) [
            'action' => 'delete',
            'resourceType' => 'garden.bed',
            'resourceId' => $bedId->toRfc4122(),
            'before' => (object) [
                'name' => 'South bed',
                'status' => 'planted',
                'plantedAt' => '2026-12-15T09:30:00+00:00',
                'gardenerId' => null,
                'notes' => 'Raised',
                'label' => null,
                'contactEmail' => null,
                'garden' => $this->gardenId->toBase32(),
            ],
            'after' => new stdClass(),
        ], $events[2]['data']);
        new EventContract(dirname(__DIR__, 5) . '/contracts/events', AuditEmitter::TYPE)->assertProduced($events[2]['event']);
    }

    public function testACommandThatFailsAfterItsChangeWasFlushedLeavesNoAuditEvent(): void
    {
        try {
            $this->dispatch($this->plant(new Ulid(), fail: true));
            self::fail('The command did not fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('Failed after the bed was flushed.', $exception->getMessage());
        }

        self::assertSame([], $this->events());
        self::assertSame(0, $this->beds());
    }

    public function testAnEventLongerThanTheLimitFailsTheCommandAndCommitsNothing(): void
    {
        $this->expectException(EventTooLarge::class);

        try {
            $this->dispatch($this->plant(new Ulid(), notes: str_repeat('x', 300000)));
        } finally {
            self::assertSame([], $this->events());
            self::assertSame(0, $this->beds());
        }
    }

    public function testAChangeOfAnAuditedEntityOutsideACommandFailsAndCommitsNothing(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('The outbox requires an active command transaction.');

        $this->inTenant(function (): void {
            $entityManager = $this->entityManager();
            $entityManager->persist(new Bed($this->tenantId, new Ulid(), ($entityManager->getReference(Garden::class, $this->gardenId) ?? throw new LogicException('No such garden.')), 'North bed', BedStatus::Planted, new DateTimeImmutable(self::PLANTED_AT)));
            $entityManager->flush();
        }, function (): void {
            self::assertSame([], $this->events());
            self::assertSame(0, $this->beds());
        });
    }

    public function testAHandlerRecordsAChangeItMadeWithoutTheEntityManager(): void
    {
        $sensorId = new Ulid();

        $this->dispatch(new RecordReading($this->principal, $this->tenantId, $sensorId, 1, 2));

        $events = $this->events();
        self::assertCount(1, $events);
        self::assertEquals((object) [
            'action' => 'update',
            'resourceType' => 'garden.sensor',
            'resourceId' => $sensorId->toRfc4122(),
            'before' => (object) ['reading' => 1],
            'after' => (object) ['reading' => 2],
        ], $events[0]['data']);
    }

    public function testEveryAuditEventIsAnAggregateOfItsOwn(): void
    {
        $bedId = new Ulid();
        $this->dispatch($this->plant($bedId));
        $this->dispatch(new ChangeBed($this->principal, $this->tenantId, $bedId, name: 'South bed'));

        $events = $this->events();
        self::assertCount(2, array_unique(array_column($events, 'aggregateid')));
        self::assertSame([1, 1], array_column($events, 'aggregate_version'));
    }

    /**
     * Flushes $changes in the scope of a command and expects the audit to refuse them with $message, committing nothing,
     * so that the outbox still holds as many events as before.
     */
    private function assertRefused(string $message, Closure $changes, int $events = 0): void
    {
        try {
            $this->flush($changes);
            self::fail('The flush was not refused.');
        } catch (LogicException $exception) {
            self::assertSame($message, $exception->getMessage());
        }
        self::assertCount($events, $this->events());
    }

    /**
     * Flushes $changes in the scope of a command of the principal, in a transaction of the tenant.
     *
     * @param Closure(): void $changes
     */
    private function flush(Closure $changes): void
    {
        $this->inTenant(function () use ($changes): void {
            CommandFlush::run(self::getContainer(), $changes, $this->principal);
        });
    }

    /**
     * A bed of the tenant, stored without the audit.
     */
    private function bed(): Ulid
    {
        $bedId = new Ulid();
        $system = Tables::system();
        try {
            $system->insert('audit_bed', ['tenant_id' => $this->tenantId->toRfc4122(), 'id' => $bedId->toRfc4122(), 'garden_id' => $this->gardenId->toRfc4122(), 'name' => 'Nursery', 'status' => 'planted', 'planted_at' => self::PLANTED_AT]);
        } finally {
            $system->close();
        }

        return $bedId;
    }

    /**
     * The allotment of a tenant, stored without the audit.
     */
    private function allotment(Ulid $tenantId): void
    {
        $system = Tables::system();
        try {
            $system->insert('audit_allotment', ['tenant_id' => $tenantId->toRfc4122()]);
        } finally {
            $system->close();
        }
    }

    /**
     * A tray of the allotment of a tenant, stored without the audit.
     */
    private function tray(Ulid $tenantId): Ulid
    {
        $trayId = new Ulid();
        $system = Tables::system();
        try {
            $system->insert('audit_tray', ['tenant_id' => $tenantId->toRfc4122(), 'id' => $trayId->toRfc4122()]);
        } finally {
            $system->close();
        }

        return $trayId;
    }

    private function allotmentReference(Ulid $tenantId): Allotment
    {
        return $this->entityManager()->getReference(Allotment::class, $tenantId) ?? throw new LogicException('No such allotment.');
    }

    private function bedReference(Ulid $tenantId, Ulid $bedId): Bed
    {
        return $this->entityManager()->getReference(Bed::class, ['tenantId' => $tenantId, 'id' => $bedId]) ?? throw new LogicException('No such bed.');
    }

    /**
     * The tray, loaded, since the entity manager makes no reference to an entity with an association in its key.
     */
    private function trayOf(Ulid $tenantId, Ulid $trayId): Tray
    {
        return $this->entityManager()->find(Tray::class, ['allotment' => $tenantId, 'id' => $trayId]) ?? throw new LogicException('No such tray.');
    }

    private function seedling(Ulid $seedlingId): Seedling
    {
        return $this->entityManager()->find(Seedling::class, ['tenantId' => $this->tenantId, 'id' => $seedlingId]) ?? throw new LogicException('No such seedling.');
    }

    private function plant(Ulid $bedId, ?Uuid $gardenerId = null, ?string $notes = null, ?string $label = null, ?string $lockCode = null, bool $fail = false): PlantBed
    {
        return new PlantBed($this->principal, $this->tenantId, $bedId, $this->gardenId, 'North bed', new DateTimeImmutable(self::PLANTED_AT), $gardenerId, $notes, $label, $lockCode, fail: $fail);
    }

    private function dispatch(Command $command): void
    {
        $bus = self::getContainer()->get(CommandBus::class);
        self::assertInstanceOf(CommandBus::class, $bus);
        $this->inTenant(static fn() => $bus->dispatch($command));
    }

    /**
     * Runs $work in a transaction of the tenant, as a request does, then $after outside it.
     *
     * @param callable(): mixed $work
     * @param ?callable(): void $after
     */
    private function inTenant(callable $work, ?callable $after = null): void
    {
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        $context->reset();
        $context->enter($this->tenantId);
        try {
            $transaction->run($work);
        } finally {
            $this->entityManager()->clear();
            $context->reset();
            if (null !== $after) {
                $after();
            }
        }
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    /**
     * The outbox rows in the order of their position, each with its payload and its decoded event.
     *
     * @return list<array{tenant_id: string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, payload: string, event: stdClass, data: stdClass}>
     */
    private function events(): array
    {
        $system = Tables::system();
        try {
            $rows = $system->createQueryBuilder()
                ->select('tenant_id', 'aggregatetype', 'aggregateid', 'aggregate_version', 'type', 'topic', 'payload')
                ->from('outbox')
                ->orderBy('position')
                ->executeQuery()
                ->fetchAllAssociative();
        } finally {
            $system->close();
        }
        $events = [];
        foreach ($rows as $row) {
            $text = static function (string $column) use ($row): string {
                $value = $row[$column] ?? null;
                self::assertIsString($value);

                return $value;
            };
            $version = $row['aggregate_version'] ?? null;
            self::assertIsInt($version);
            $event = json_decode($text('payload'), flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $event);
            $data = $event->data ?? null;
            self::assertInstanceOf(stdClass::class, $data);
            $events[] = [
                'tenant_id' => $text('tenant_id'),
                'aggregatetype' => $text('aggregatetype'),
                'aggregateid' => $text('aggregateid'),
                'aggregate_version' => $version,
                'type' => $text('type'),
                'topic' => $text('topic'),
                'payload' => $text('payload'),
                'event' => $event,
                'data' => $data,
            ];
        }

        return $events;
    }

    private function beds(): int
    {
        return $this->rows('audit_bed');
    }

    private function rows(string $table): int
    {
        $system = Tables::system();
        try {
            $count = $system->createQueryBuilder()->select('count(*)')->from($table)->executeQuery()->fetchOne();
            self::assertIsInt($count);

            return $count;
        } finally {
            $system->close();
        }
    }

    protected static function getKernelClass(): string
    {
        return AuditKernel::class;
    }
}
