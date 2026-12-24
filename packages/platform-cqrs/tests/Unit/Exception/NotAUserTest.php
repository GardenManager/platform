<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Exception;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(NotAUser::class)]
final class NotAUserTest extends TestCase
{
    public function testAServiceIsForbiddenWhatOnlyAUserHas(): void
    {
        $problem = NotAUser::principal(Principal::service('audit'));

        self::assertSame(['not-a-user', 'Not a user', 403], [$problem->type(), $problem->title(), $problem->status()]);
        self::assertSame('service:audit is not a user.', $problem->getMessage());
        self::assertSame(['principal' => 'service:audit'], $problem->context());
    }
}
