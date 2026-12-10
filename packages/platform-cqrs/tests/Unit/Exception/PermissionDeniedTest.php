<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Exception;

use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Exception\PermissionDenied;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\DescribeProbeQuery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(PermissionDenied::class)]
final class PermissionDeniedTest extends TestCase
{
    public function testIsAForbiddenProblemThatKeepsTheMessageClassInTheLogContext(): void
    {
        $tenant = new Ulid();
        $denied = new PermissionDenied(Principal::service('audit'), 'can_view_probe', new ObjectReference('tenant', $tenant), DescribeProbeQuery::class);

        self::assertSame([403, 'permission-denied'], [$denied->status(), $denied->type()]);
        self::assertSame('service:audit lacks can_view_probe on tenant:' . $tenant . '.', $denied->getMessage());
        self::assertSame(DescribeProbeQuery::class, $denied->context()['message_class'] ?? null);
    }
}
