<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Unit\AuditLog;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Domain\Entity\AuditEntry;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(AuditEntry::class)]
final class AuditEntryTest extends TestCase
{
    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';

    public function testAnEntryKeepsWhatItRecords(): void
    {
        $tenant = new Ulid();
        $id = AuditEntry::newId();
        $source = new Ulid();
        $resource = Uuid::fromString('019b1a8a-5af2-5b89-e922-56e2f16de83f');
        $time = new DateTimeImmutable('2026-12-15T12:00:00Z');

        $entry = AuditEntry::record($tenant, $id, $source, $time, 'service:identity', 'user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a', AuditAction::Update, 'identity.tenant', $resource, ['status' => 'active'], ['status' => 'suspended'], self::TRACE_ID);

        self::assertSame($tenant, $entry->tenantId());
        self::assertSame($id, $entry->id());
        self::assertSame($source, $entry->sourceEventId());
        self::assertSame($time, $entry->occurredAt());
        self::assertSame('service:identity', $entry->actor());
        self::assertSame('user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a', $entry->onBehalfOf());
        self::assertSame(AuditAction::Update, $entry->action());
        self::assertSame('identity.tenant', $entry->resourceType());
        self::assertSame($resource, $entry->resourceId());
        self::assertSame(['status' => 'active'], $entry->beforeValues());
        self::assertSame(['status' => 'suspended'], $entry->afterValues());
        self::assertSame(self::TRACE_ID, $entry->traceId());
    }

    public function testEmptyValuesBeforeACreationAndAfterADeletionAreNone(): void
    {
        $created = self::entry(AuditAction::Create, [], ['role' => 'owner']);
        $deleted = self::entry(AuditAction::Delete, ['role' => 'owner'], []);

        self::assertNull($created->beforeValues());
        self::assertSame(['role' => 'owner'], $created->afterValues());
        self::assertSame(['role' => 'owner'], $deleted->beforeValues());
        self::assertNull($deleted->afterValues());
    }

    #[TestWith([''])]
    #[TestWith(['00000000000000000000000000000000'])]
    #[TestWith(['4BF92F3577B34DA6A3CE929D0E0E4736'])]
    #[TestWith(['4bf92f3577b34da6a3ce929d0e0e473'])]
    #[TestWith(['4bf92f3577b34da6a3ce929d0e0e4736' . "\n"])]
    public function testAnythingButATraceIdIsRefused(string $traceId): void
    {
        $this->expectException(InvalidArgumentException::class);

        self::entry(AuditAction::Update, ['status' => 'active'], ['status' => 'suspended'], $traceId);
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private static function entry(AuditAction $action, array $before, array $after, string $traceId = self::TRACE_ID): AuditEntry
    {
        return AuditEntry::record(new Ulid(), AuditEntry::newId(), new Ulid(), new DateTimeImmutable(), 'user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a', null, $action, 'identity.membership', Uuid::v7(), $before, $after, $traceId);
    }
}
