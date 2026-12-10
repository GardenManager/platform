<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\User\Domain\Exception;

use GardenManager\Identity\User\Domain\Exception\NotAUser;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(UserNotFound::class)]
#[CoversClass(NotAUser::class)]
final class ProblemTypesTest extends TestCase
{
    public function testAMissingRecordIsA404NamingTheLoginHook(): void
    {
        $id = Uuid::fromString('cec7633c-828d-5577-8a4a-bbc0cc5aacfe');

        $problem = UserNotFound::withPrincipalId($id);

        self::assertSame(['user-not-found', 'User not found', 404], [$problem->type(), $problem->title(), $problem->status()]);
        self::assertSame('Principal cec7633c-828d-5577-8a4a-bbc0cc5aacfe has no user record; POST /v1/me/session creates it.', $problem->getMessage());
        self::assertSame(['principal_id' => 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe'], $problem->context());
    }

    public function testAServicePrincipalIsAForbiddenNotAUser(): void
    {
        $problem = NotAUser::principal('service:audit');

        self::assertSame(['not-a-user', 'Not a user', 403], [$problem->type(), $problem->title(), $problem->status()]);
        self::assertSame('service:audit is not a user and has no user record.', $problem->getMessage());
    }
}
