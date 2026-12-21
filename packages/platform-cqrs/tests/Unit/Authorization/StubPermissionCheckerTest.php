<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Authorization;

use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Authorization\StubPermissionChecker;
use GardenManager\Platform\Cqrs\Tests\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\Uid\Ulid;

#[CoversClass(StubPermissionChecker::class)]
final class StubPermissionCheckerTest extends TestCase
{
    public function testAllowsAndLogsAWarning(): void
    {
        $logger = new RecordingLogger();
        $tenant = new ObjectReference('tenant', new Ulid());

        self::assertTrue(new StubPermissionChecker($logger)->isGranted(Principal::service('audit'), 'can_view_audit_log', $tenant, false));
        self::assertSame(LogLevel::WARNING, $logger->records[0]['level'] ?? null);
        self::assertSame(
            ['permission' => 'can_view_audit_log', 'object' => (string) $tenant, 'principal' => 'service:audit'],
            $logger->records[0]['context'],
        );
    }
}
