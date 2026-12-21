<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Unit\Checker;

use GardenManager\Platform\Authz\Checker\CheckMemo;
use GardenManager\Platform\Authz\Consistency;
use GardenManager\Platform\Authz\TupleKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CheckMemo::class)]
final class CheckMemoTest extends TestCase
{
    private const string ALICE = 'user:0b0c5c46-8d3e-5f3a-9f0e-6c1b7f2b5a11';

    public function testGivesTheAnswerOfACheckAskedBeforeUntilReset(): void
    {
        $memo = new CheckMemo();
        $check = new TupleKey(self::ALICE, 'can_view_tenant', 'tenant:01JF0000000000000000000000');

        self::assertNull($memo->answer($check, false));
        $memo->remember($check, true, Consistency::MinimizeLatency);
        self::assertTrue($memo->answer($check, false));

        $memo->reset();
        self::assertNull($memo->answer($check, false));
    }

    public function testAnAccessChangeTakesOnlyAnAnswerOfHigherConsistency(): void
    {
        $memo = new CheckMemo();
        $check = new TupleKey(self::ALICE, 'can_manage_members', 'tenant:01JF0000000000000000000000');

        $memo->remember($check, false, Consistency::MinimizeLatency);
        self::assertNull($memo->answer($check, true));

        $memo->remember($check, true, Consistency::HigherConsistency);
        self::assertTrue($memo->answer($check, true));
        self::assertTrue($memo->answer($check, false));
    }

    public function testForgetsTheAnswersOfOneUser(): void
    {
        $memo = new CheckMemo();
        $alice = new TupleKey(self::ALICE, 'can_view_tenant', 'tenant:01JF0000000000000000000000');
        $bob = new TupleKey('user:4a7e2f1c-2b6d-5e8f-8a1b-3c4d5e6f7a81', 'can_view_tenant', 'tenant:01JF0000000000000000000000');
        $memo->remember($alice, true, Consistency::MinimizeLatency);
        $memo->remember($bob, true, Consistency::MinimizeLatency);

        $memo->forget(self::ALICE);

        self::assertNull($memo->answer($alice, false));
        self::assertTrue($memo->answer($bob, false));
    }
}
