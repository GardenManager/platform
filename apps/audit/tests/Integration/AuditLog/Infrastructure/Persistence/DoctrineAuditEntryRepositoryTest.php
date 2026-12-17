<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\AuditLog\Infrastructure\Persistence;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Audit\AuditLog\Domain\Entity\AuditEntry;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Audit\AuditLog\Domain\Persistence\AuditEntryRepository;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryFilter;
use GardenManager\Audit\AuditLog\Infrastructure\Persistence\DoctrineAuditEntryRepository;
use GardenManager\Audit\Tests\Fixture\AuditLog\StoredAuditEntries;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Each test runs in a transaction of its own tenant that it rolls back.
 */
#[CoversClass(DoctrineAuditEntryRepository::class)]
final class DoctrineAuditEntryRepositoryTest extends KernelTestCase
{
    private Ulid $tenant;
    private DateTimeImmutable $occurredAt;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->tenant = new Ulid();
        $this->occurredAt = StoredAuditEntries::month()->modify('+1 hour');
        $this->service(TenantContext::class)->enter($this->tenant);
        $this->service(TenantTransaction::class)->begin();
    }

    protected function tearDown(): void
    {
        $this->service(TenantTransaction::class)->rollBack();
        $this->service(TenantContext::class)->reset();
        parent::tearDown();
    }

    public function testAnEntryIsAppendedWithEveryValueOfIt(): void
    {
        $entry = $this->entry(new Ulid(), action: AuditAction::Create, before: [], after: ['role' => 'owner', 'labels' => ['a', 'b']], onBehalfOf: StoredAuditEntries::ACTOR);

        self::assertTrue($this->repository()->add($entry));

        $stored = $this->stored();
        self::assertCount(1, $stored);
        self::assertTrue($entry->tenantId()->equals($stored[0]->tenantId()));
        self::assertTrue($entry->id()->equals($stored[0]->id()));
        self::assertTrue($entry->sourceEventId()->equals($stored[0]->sourceEventId()));
        self::assertEquals($entry->occurredAt(), $stored[0]->occurredAt());
        self::assertSame('service:identity', $stored[0]->actor());
        self::assertSame(StoredAuditEntries::ACTOR, $stored[0]->onBehalfOf());
        self::assertSame(AuditAction::Create, $stored[0]->action());
        self::assertSame('identity.membership', $stored[0]->resourceType());
        self::assertTrue($entry->resourceId()->equals($stored[0]->resourceId()));
        self::assertNull($stored[0]->beforeValues());
        self::assertSame(['role' => 'owner', 'labels' => ['a', 'b']], $stored[0]->afterValues());
        self::assertSame(StoredAuditEntries::TRACE_ID, $stored[0]->traceId());
    }

    public function testTheEntryOfASourceEventTheLogHoldsIsLeftAsItIsAndTheTransactionGoesOn(): void
    {
        $source = new Ulid();
        $first = $this->entry($source, after: ['status' => 'active']);
        $this->repository()->add($first);

        self::assertFalse($this->repository()->add($this->entry($source, after: ['status' => 'suspended'])));

        $other = $this->entry(new Ulid());
        self::assertTrue($this->repository()->add($other));
        $stored = $this->stored();
        self::assertSame([$first->id()->toBase32(), $other->id()->toBase32()], array_map(static fn(AuditEntry $entry): string => $entry->id()->toBase32(), $stored));
        self::assertSame(['status' => 'active'], ($stored[0] ?? self::fail('The first entry is gone.'))->afterValues());
    }

    public function testAnEntryWhoseIdIsTakenFailsAsAnyOtherUniqueViolation(): void
    {
        $first = $this->entry(new Ulid());
        $this->repository()->add($first);

        try {
            $this->repository()->add($this->entry(new Ulid(), id: $first->id()));
            self::fail('An entry with the id of another one was appended.');
        } catch (UniqueConstraintViolationException $violation) {
            self::assertStringContainsString('_pkey', $violation->getMessage());
        }

        self::assertCount(1, $this->stored());
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function entry(Ulid $sourceEventId, ?Ulid $id = null, AuditAction $action = AuditAction::Update, array $before = ['status' => 'active'], array $after = ['status' => 'suspended'], ?string $onBehalfOf = null): AuditEntry
    {
        return AuditEntry::record($this->tenant, $id ?? AuditEntry::newId(), $sourceEventId, $this->occurredAt, 'service:identity', $onBehalfOf, $action, 'identity.membership', Uuid::fromString(new Ulid()->toRfc4122()), $before, $after, StoredAuditEntries::TRACE_ID);
    }

    /**
     * The entries of the tenant, as the database holds them, in the order of their ids.
     *
     * @return list<AuditEntry>
     */
    private function stored(): array
    {
        $this->service(EntityManagerInterface::class)->clear();
        $entries = $this->repository()->newestOlderThan($this->tenant, new AuditEntryFilter(), null, 10);
        usort($entries, static fn(AuditEntry $left, AuditEntry $right): int => $left->id()->toBase32() <=> $right->id()->toBase32());

        return $entries;
    }

    private function repository(): AuditEntryRepository
    {
        return $this->service(AuditEntryRepository::class);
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
