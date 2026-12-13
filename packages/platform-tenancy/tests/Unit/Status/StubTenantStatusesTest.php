<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit\Status;

use GardenManager\Platform\Tenancy\Status\StubTenantStatuses;
use GardenManager\Platform\Tenancy\Status\TenantStatus;
use GardenManager\Platform\Tenancy\Status\UnknownTenantStatuses;
use GardenManager\Platform\Tenancy\Tests\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\Uid\Ulid;

#[CoversClass(StubTenantStatuses::class)]
#[CoversClass(UnknownTenantStatuses::class)]
final class StubTenantStatusesTest extends TestCase
{
    public function testTheStubTakesEveryTenantForActiveAndSaysSo(): void
    {
        $logger = new RecordingLogger();
        $tenant = new Ulid();

        self::assertSame(TenantStatus::Active, new StubTenantStatuses($logger)->status($tenant));
        self::assertSame([[LogLevel::WARNING, 'The stub tenant statuses took tenant {tenant} for active.', ['tenant' => $tenant->toString()]]], $logger->records);
    }

    public function testTheUnknownStatusesKnowNoTenant(): void
    {
        self::assertNull(new UnknownTenantStatuses()->status(new Ulid()));
    }
}
