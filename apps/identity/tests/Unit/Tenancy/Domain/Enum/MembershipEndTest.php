<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Domain\Enum;

use GardenManager\Identity\Tenancy\Domain\Enum\MembershipEnd;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(MembershipEnd::class)]
final class MembershipEndTest extends TestCase
{
    public function testAUserLeavesByThemselvesAndIsRemovedByAnyoneElse(): void
    {
        $user = Uuid::v4();

        self::assertSame(MembershipEnd::Left, MembershipEnd::by(Uuid::fromString($user->toRfc4122()), $user));
        self::assertSame(MembershipEnd::Removed, MembershipEnd::by(Uuid::v4(), $user));
    }
}
