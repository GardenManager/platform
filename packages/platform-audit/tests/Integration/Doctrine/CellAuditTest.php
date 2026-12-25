<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Integration\Doctrine;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Platform\Audit\AuditEmitter;
use GardenManager\Platform\Audit\Doctrine\AuditedEntity;
use GardenManager\Platform\Audit\Doctrine\AuditListener;
use GardenManager\Platform\Audit\Doctrine\EntityAudit;
use GardenManager\Platform\Audit\Testing\CommandFlush;
use GardenManager\Platform\Audit\Tests\Fixture\AuditKernel;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Garden;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Nursery;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Orangery;
use GardenManager\Platform\Audit\Tests\Fixture\Tables;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The audited entities of the cell: each change is one event without a tenant, written outside every tenant only, with
 * its masked values in no part of the outbox row.
 */
#[CoversClass(AuditListener::class)]
#[CoversClass(AuditedEntity::class)]
#[CoversClass(AuditEmitter::class)]
#[CoversClass(EntityAudit::class)]
final class CellAuditTest extends KernelTestCase
{
    private Principal $principal;

    protected function setUp(): void
    {
        Tables::create();
        $this->principal = Principal::user(Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), 'alice'));
    }

    public function testEachChangeOfAnEntityOfTheCellIsOneEventWithoutATenant(): void
    {
        $id = Uuid::v4();
        $this->flush(fn() => $this->entityManager()->persist(new Nursery($id, 'Quince Ltd', 3, new DateTimeImmutable())));
        $this->flush(function () use ($id): void {
            $nursery = $this->nursery($id);
            $nursery->owner = 'Medlar Ltd';
            $nursery->beds = 4;
        });
        $this->flush(function () use ($id): void {
            $this->nursery($id)->updatedAt = new DateTimeImmutable('2030-01-01T00:00:00Z');
        });
        $this->flush(fn() => $this->entityManager()->remove($this->nursery($id)));

        $resource = ['resourceType' => 'garden.nursery', 'resourceId' => $id->toRfc4122()];
        $none = new stdClass();
        self::assertEquals([
            (object) ['action' => 'create', ...$resource, 'before' => $none, 'after' => (object) ['owner' => AuditEmitter::MASKED, 'beds' => 3]],
            (object) ['action' => 'update', ...$resource, 'before' => (object) ['owner' => AuditEmitter::MASKED, 'beds' => 3], 'after' => (object) ['owner' => AuditEmitter::MASKED, 'beds' => 4]],
            (object) ['action' => 'delete', ...$resource, 'before' => (object) ['owner' => AuditEmitter::MASKED, 'beds' => 4], 'after' => $none],
        ], $this->recorded());
        self::assertSame([], Tables::outboxEvents(AuditEmitter::TYPE));
    }

    public function testAnEntityInsertedWithoutTheEntityManagerIsRecordedWithItsMasksAndExclusions(): void
    {
        $nursery = new Nursery(Uuid::v4(), 'Quince Ltd', 3, new DateTimeImmutable());

        $this->flush(function () use ($nursery): void {
            $this->entityAudit()->created($nursery);
        });

        self::assertEquals([(object) [
            'action' => 'create',
            'resourceType' => 'garden.nursery',
            'resourceId' => $nursery->id->toRfc4122(),
            'before' => new stdClass(),
            'after' => (object) ['owner' => AuditEmitter::MASKED, 'beds' => 3],
        ]], $this->recorded());
    }

    public function testAnEntityDeletedWithoutTheEntityManagerIsRecordedWithItsLastValues(): void
    {
        $nursery = new Nursery(Uuid::v4(), 'Quince Ltd', 3, new DateTimeImmutable());

        $this->flush(function () use ($nursery): void {
            $this->entityAudit()->deleted($nursery);
        });

        self::assertEquals([(object) [
            'action' => 'delete',
            'resourceType' => 'garden.nursery',
            'resourceId' => $nursery->id->toRfc4122(),
            'before' => (object) ['owner' => AuditEmitter::MASKED, 'beds' => 3],
            'after' => new stdClass(),
        ]], $this->recorded());
    }

    public function testAnEntityThatIsNotAuditedIsNotRecordedByHandEither(): void
    {
        $this->assertRefused(Garden::class . ' is not audited.', function (): void {
            $this->entityAudit()->created(new Garden(new Ulid(), 'Riverside'));
        });
        $this->assertRefused(Garden::class . ' is not audited.', function (): void {
            $this->entityAudit()->deleted(new Garden(new Ulid(), 'Riverside'));
        });
    }

    public function testAChangeOfTheCellInsideATenantFailsTheFlushAndCommitsNothing(): void
    {
        $tenant = new Ulid();

        $this->assertRefused(sprintf('A fact of the cell cannot be emitted inside the tenant %s.', $tenant), fn() => $this->entityManager()->persist(new Nursery(Uuid::v4(), null, 1, new DateTimeImmutable())), $tenant);

        $system = Tables::system();
        try {
            self::assertSame(0, $system->fetchOne('SELECT count(*) FROM audit_nursery'));
        } finally {
            $system->close();
        }
    }

    public function testAnEntityOfTheCellThatMapsATenantFailsTheFlush(): void
    {
        $this->assertRefused('The audited entity ' . Orangery::class . ' of the cell maps a tenant to the column tenant_id.', fn() => $this->entityManager()->persist(new Orangery(new Ulid(), new Ulid())));
    }

    /**
     * The data of the events of the cell in the outbox, each checked against its contract.
     *
     * @return list<mixed>
     */
    private function recorded(): array
    {
        $data = [];
        foreach (Tables::outboxEvents(AuditEmitter::CELL_TYPE) as ['tenant_id' => $tenant, 'event' => $event]) {
            self::assertNull($tenant);
            self::assertObjectNotHasProperty('tenant', $event);
            self::assertSame((string) $this->principal, $event->actor ?? null);
            self::assertDoesNotMatchRegularExpression('/Quince|Medlar/', json_encode($event, JSON_THROW_ON_ERROR));
            new EventContract(dirname(__DIR__, 5) . '/contracts/events', AuditEmitter::CELL_TYPE)->assertProduced($event);
            $data[] = $event->data ?? null;
        }

        return $data;
    }

    private function assertRefused(string $message, Closure $changes, ?Ulid $tenant = null): void
    {
        try {
            $this->flush($changes, $tenant);
            self::fail('The change was not refused.');
        } catch (LogicException $refusal) {
            self::assertSame($message, $refusal->getMessage());
        }
        self::assertSame([], [...Tables::outboxEvents(AuditEmitter::CELL_TYPE), ...Tables::outboxEvents(AuditEmitter::TYPE)]);
    }

    /**
     * Flushes $changes in the scope of a command of the principal, in a transaction outside every tenant or inside $tenant.
     */
    private function flush(Closure $changes, ?Ulid $tenant = null): void
    {
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        $context->reset();
        if (null !== $tenant) {
            $context->enter($tenant);
        }
        try {
            $transaction->run(fn() => CommandFlush::run(self::getContainer(), static function () use ($changes): void {
                $changes();
            }, $this->principal));
        } finally {
            $this->entityManager()->clear();
            $context->reset();
        }
    }

    private function nursery(Uuid $id): Nursery
    {
        return $this->entityManager()->find(Nursery::class, $id) ?? self::fail('The nursery was not stored.');
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private function entityAudit(): EntityAudit
    {
        $audit = self::getContainer()->get(EntityAudit::class);
        self::assertInstanceOf(EntityAudit::class, $audit);

        return $audit;
    }

    protected static function getKernelClass(): string
    {
        return AuditKernel::class;
    }
}
