<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Unit\AuditLog\Application\Command;

use DomainException;
use GardenManager\Audit\AuditLog\Application\Command\CreateAuditPartitionCommand;
use GardenManager\Audit\AuditLog\Application\Command\CreateAuditPartitionCommandHandler;
use GardenManager\Audit\AuditLog\Application\Command\DropAuditPartitionCommand;
use GardenManager\Audit\AuditLog\Application\Command\DropAuditPartitionCommandHandler;
use GardenManager\Audit\AuditLog\Domain\Enum\PartitionedLog;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionRetention;
use GardenManager\Audit\Tests\Fixture\AuditLog\InMemoryAuditPartitions;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Observability\Trace\TraceContext;
use GardenManager\Platform\Observability\Trace\TraceParent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

#[CoversClass(CreateAuditPartitionCommandHandler::class)]
#[CoversClass(DropAuditPartitionCommandHandler::class)]
final class AuditPartitionCommandHandlersTest extends TestCase
{
    public function testAPartitionIsCreatedAndRecordedOnceAfterTheLock(): void
    {
        $month = self::month('2099_02');
        $partitions = new InMemoryAuditPartitions([self::month('2099_01')]);
        $handler = new CreateAuditPartitionCommandHandler($partitions, new MockClock('2098-12-16 10:00:00 UTC'), self::traced(), new NullLogger());

        $handler(new CreateAuditPartitionCommand(Principal::service('audit'), PartitionedLog::Tenants, $month));
        $handler(new CreateAuditPartitionCommand(Principal::service('audit'), PartitionedLog::Tenants, $month));

        self::assertSame(['lock', 'create audit_entry_2099_02', 'lock'], $partitions->calls);
        self::assertCount(1, $partitions->changes);
    }

    public function testAMonthPastTheRetentionIsDroppedAndRecordedOnceAfterTheLock(): void
    {
        $month = self::month('2099_05');
        $partitions = new InMemoryAuditPartitions([$month, self::month('2099_06')]);
        $handler = new DropAuditPartitionCommandHandler($partitions, new MockClock('2100-06-01 00:00:00 UTC'), self::traced(), new NullLogger());

        $handler(new DropAuditPartitionCommand(Principal::service('audit'), PartitionedLog::Tenants, $month, new PartitionRetention(12)));
        $handler(new DropAuditPartitionCommand(Principal::service('audit'), PartitionedLog::Tenants, $month, new PartitionRetention(12)));

        self::assertSame(['lock', 'drop audit_entry_2099_05', 'lock'], $partitions->calls);
        self::assertCount(1, $partitions->changes);
        self::assertSame(['audit_entry_2099_06'], array_map(static fn(PartitionMonth $kept): string => $kept->partitionName(PartitionedLog::Tenants), $partitions->months(PartitionedLog::Tenants)));
    }

    public function testAMonthWithinTheRetentionIsNeverDropped(): void
    {
        $month = self::month('2099_06');
        $partitions = new InMemoryAuditPartitions([$month]);
        $handler = new DropAuditPartitionCommandHandler($partitions, new MockClock('2100-06-30 23:59:59 UTC'), self::traced(), new NullLogger());

        try {
            $handler(new DropAuditPartitionCommand(Principal::service('audit'), PartitionedLog::Tenants, $month, new PartitionRetention(12)));
            self::fail('The partition of a month within the retention was dropped.');
        } catch (DomainException $refused) {
            self::assertSame('The partition audit_entry_2099_06 holds entries younger than 12 months.', $refused->getMessage());
        }

        self::assertSame([], $partitions->calls);
        self::assertSame([], $partitions->changes);
    }

    private static function month(string $suffix): PartitionMonth
    {
        return PartitionMonth::fromPartitionName(PartitionedLog::Tenants, 'audit_entry_' . $suffix) ?? self::fail('No month: ' . $suffix);
    }

    private static function traced(): TraceContext
    {
        return new class implements TraceContext {
            public function traceParent(): TraceParent
            {
                return new TraceParent('4bf92f3577b34da6a3ce929d0e0e4736', '00f067aa0ba902b7', TraceParent::SAMPLED);
            }

            public function traceState(): ?string
            {
                return null;
            }
        };
    }
}
