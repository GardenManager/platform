<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Authorization;

use GardenManager\Platform\Cqrs\Authorization\InterimPermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Tests\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\Uid\Ulid;

#[CoversClass(InterimPermissionChecker::class)]
final class InterimPermissionCheckerTest extends TestCase
{
    public function testDeniesEveryPermissionWithoutTheSetting(): void
    {
        $logger = new RecordingLogger();
        $tenant = new ObjectReference('tenant', new Ulid());

        self::assertFalse(new InterimPermissionChecker(false, $logger)->isGranted(Principal::service('audit'), 'can_view_audit_log', $tenant));
        self::assertSame([], $logger->records);
    }

    public function testWithTheSettingAllowsEachPermissionAndLogsAWarning(): void
    {
        $logger = new RecordingLogger();
        $tenant = new ObjectReference('tenant', new Ulid());

        self::assertTrue(new InterimPermissionChecker(true, $logger)->isGranted(Principal::service('audit'), 'can_view_audit_log', $tenant));
        self::assertSame(LogLevel::WARNING, $logger->records[0]['level'] ?? null);
        self::assertSame(
            ['permission' => 'can_view_audit_log', 'object' => (string) $tenant, 'principal' => 'service:audit'],
            $logger->records[0]['context'],
        );
    }
}
