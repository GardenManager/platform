<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Tests\Unit\Problem;

use GardenManager\Platform\ApiClient\Problem\Problem;
use GardenManager\Platform\ApiClient\Problem\Violation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(Problem::class)]
#[CoversClass(Violation::class)]
final class ProblemTest extends TestCase
{
    public function testKeepsTheMembersAndTheStatusOfTheResponse(): void
    {
        $problem = Problem::fromMembers(404, [
            'type' => 'user-not-found',
            'title' => 'User not found',
            'status' => 400,
            'detail' => 'No record.',
            'instance' => '/v1/me',
        ]);

        self::assertSame(404, $problem->status);
        self::assertSame('user-not-found', $problem->type);
        self::assertSame('User not found', $problem->title);
        self::assertSame('No record.', $problem->detail);
        self::assertSame([], $problem->violations);
        self::assertSame(['instance' => '/v1/me'], $problem->extensions);
    }

    #[TestWith(['60', 60])]
    #[TestWith([null, null])]
    #[TestWith(['Wed, 23 Dec 2026 10:00:00 GMT', null])]
    #[TestWith(['-1', null])]
    #[TestWith(['99999999999999999999', null])]
    public function testReadsTheSecondsOfRetryAfter(?string $header, ?int $seconds): void
    {
        self::assertSame($seconds, Problem::fromMembers(429, [], $header)->retryAfter);
    }

    public function testAMissingOrMistypedMemberHasItsDefault(): void
    {
        $problem = Problem::fromMembers(500, ['type' => '', 'title' => 42, 'detail' => ['not text']]);

        self::assertSame(Problem::DEFAULT_TYPE, $problem->type);
        self::assertSame('', $problem->title);
        self::assertNull($problem->detail);
        self::assertSame(Problem::DEFAULT_TYPE, Problem::fromMembers(500, [])->type);
    }

    public function testKeepsOnlyTheViolationsWithAPropertyPathAndAMessage(): void
    {
        $problem = Problem::fromMembers(422, ['type' => 'validation-failed', 'violations' => [
            ['propertyPath' => 'name', 'message' => 'Too long.', 'code' => 'too-long'],
            ['propertyPath' => '', 'message' => 'About the whole object.', 'code' => 42],
            ['message' => 'Without a path.'],
            ['propertyPath' => 'email'],
            'not an object',
        ]]);

        self::assertEquals([new Violation('name', 'Too long.', 'too-long'), new Violation('', 'About the whole object.')], $problem->violations);
        self::assertSame([], Problem::fromMembers(422, ['violations' => 'none'])->violations);
    }
}
