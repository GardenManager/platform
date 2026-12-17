<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit\Status;

use GardenManager\Platform\Tenancy\Status\InterimTenantStatuses;
use GardenManager\Platform\Tenancy\Status\TenantStatus;
use GardenManager\Platform\Tenancy\Tests\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\Uid\Ulid;

#[CoversClass(InterimTenantStatuses::class)]
final class InterimTenantStatusesTest extends TestCase
{
    public function testKnowsNoTenantWithoutTheSetting(): void
    {
        $logger = new RecordingLogger();

        self::assertNull(new InterimTenantStatuses(false, $logger)->status(new Ulid()));
        self::assertSame([], $logger->records);
    }

    public function testWithTheSettingTakesEveryTenantForActiveAndSaysSo(): void
    {
        $logger = new RecordingLogger();
        $tenant = new Ulid();

        self::assertSame(TenantStatus::Active, new InterimTenantStatuses(true, $logger)->status($tenant));
        self::assertSame([[LogLevel::WARNING, 'The interim tenant statuses took tenant {tenant} for active.', ['tenant' => $tenant->toString()]]], $logger->records);
    }
}
