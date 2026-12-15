<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Unit;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\BedStatus;
use GardenManager\Platform\Audit\Values;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(Values::class)]
final class ValuesTest extends TestCase
{
    public function testKeepsScalarsAndNull(): void
    {
        self::assertSame([null, true, 3, 1.5, 'North bed'], array_map(static fn(mixed $value): mixed => Values::of($value), [null, true, 3, 1.5, 'North bed']));
    }

    public function testWritesUidsEnumsAndPointsInTimeInTheFormsOfTheEvents(): void
    {
        $ulid = new Ulid();
        $uuid = Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), 'alice');
        $time = new DateTimeImmutable('2026-12-15 10:30:15.123456+01:00');

        self::assertSame($ulid->toBase32(), Values::of($ulid));
        self::assertSame($uuid->toRfc4122(), Values::of($uuid));
        self::assertSame('planted', Values::of(BedStatus::Planted));
        self::assertSame('2026-12-15T09:30:15+00:00', Values::of($time));
        self::assertSame('2026-12-15T09:30:15+00:00', Values::of($time, Types::DATETIMETZ_IMMUTABLE));
        self::assertSame('2026-12-15', Values::of($time, Types::DATE_IMMUTABLE));
        self::assertSame('10:30:15', Values::of($time, Types::TIME_IMMUTABLE));
    }

    public function testWritesTheValuesOfAListOrMapOneByOne(): void
    {
        $ulid = new Ulid();

        self::assertSame(['beds' => [$ulid->toBase32(), 'planted'], 'count' => 2], Values::of(['beds' => [$ulid, BedStatus::Planted], 'count' => 2]));
    }

    public function testRefusesAnyOtherObject(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('An audit event cannot record a value of type stdClass; exclude or mask its property.');

        Values::of(new stdClass());
    }
}
