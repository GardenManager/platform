<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Unit\AuditLog\Application\Query;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Application\Query\ListAuditEntriesQuery;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryPosition;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ListAuditEntriesQuery::class)]
final class ListAuditEntriesQueryTest extends TestCase
{
    public function testReadingTheAuditLogOfATenantNeedsThePermissionToViewItOnThatTenant(): void
    {
        $attributes = new ReflectionClass(ListAuditEntriesQuery::class)->getAttributes(RequiresPermission::class);

        self::assertCount(1, $attributes);
        $declaration = $attributes[0]->newInstance();
        self::assertSame(['can_view_audit_log', 'tenant'], [$declaration->permission, $declaration->object]);
    }

    public function testAPageStartsAfterAnEntryOrEndsBeforeOneButNotBoth(): void
    {
        $position = new AuditEntryPosition(new DateTimeImmutable('2026-12-15T10:00:00Z'), new Ulid());

        $this->expectException(InvalidArgumentException::class);
        new ListAuditEntriesQuery(self::principal(), new Ulid(), after: $position, before: $position);
    }

    #[TestWith([0])]
    #[TestWith([101])]
    public function testAPageHoldsOneToAHundredEntries(int $limit): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ListAuditEntriesQuery(self::principal(), new Ulid(), limit: $limit);
    }

    public function testAPageHoldsFiftyEntriesUnlessToldOtherwise(): void
    {
        self::assertSame(50, new ListAuditEntriesQuery(self::principal(), new Ulid())->limit);
        self::assertSame(100, new ListAuditEntriesQuery(self::principal(), new Ulid(), limit: 100)->limit);
    }

    private static function principal(): Principal
    {
        return Principal::user(Uuid::fromString('41f00e5b-bb1e-517f-a24b-23cabd50aa4a'));
    }
}
