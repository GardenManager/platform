<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Access\Application\View;

use GardenManager\Web\Access\Application\View\Member;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(Member::class)]
final class MemberTest extends TestCase
{
    private const string USER = '7c1f4a52-93d6-5e08-b1a7-2f6d8c0e4b39';

    #[TestWith(['Sam Moss', 'sam@example.com', 'Sam Moss'])]
    #[TestWith([null, 'sam@example.com', 'sam@example.com'])]
    #[TestWith([' ', 'sam@example.com', 'sam@example.com'])]
    #[TestWith(['', null, self::USER])]
    #[TestWith([null, null, self::USER])]
    public function testTheNameIsWhatTellsTheMemberFromOthers(?string $displayName, ?string $email, string $name): void
    {
        self::assertSame($name, new Member(Uuid::fromString(self::USER), $displayName, $email)->name());
    }
}
