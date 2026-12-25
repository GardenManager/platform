<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Observability;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Infrastructure\Observability\ProvisioningMetrics;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\SystemProvisioningBacklog;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Platform\Persistence\System\SystemConnection;
use OpenTelemetry\API\Globals;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * The gauges of the provisioning over the rows of every tenant of the test database, which other tests fill too.
 */
#[CoversClass(ProvisioningMetrics::class)]
#[CoversClass(SystemProvisioningBacklog::class)]
final class ProvisioningMetricsTest extends KernelTestCase
{
    private RecordedMetrics $metrics;

    protected function setUp(): void
    {
        $this->metrics = RecordedMetrics::start();
    }

    protected function tearDown(): void
    {
        $this->metrics->stop();
        parent::tearDown();
    }

    public function testTheAgeIsThatOfTheRunThatBeganFirstAndEachFailedTenantCounts(): void
    {
        $now = new DateTimeImmutable('2026-12-25 10:00:00+00:00');
        [, $failedBefore] = $this->record($now);
        $slow = StoredTenants::create(self::getContainer(), TenantStatus::Provisioning);
        StoredTenants::create(self::getContainer(), TenantStatus::Failed);
        // Before any other tenant of the test database.
        self::began($slow, '2001-01-01 00:00:00+00:00');

        [$age, $failed] = $this->record($now);

        self::assertSame($now->getTimestamp() - new DateTimeImmutable('2001-01-01 00:00:00+00:00')->getTimestamp(), $age);
        self::assertSame(1, $failed - $failedBefore);

        self::system()->createQueryBuilder()->update('tenant')->set('status', ':active')->set('run_ended_at', 'run_started_at')->where('tenant_id = :tenant')
            ->setParameter('active', TenantStatus::Active->value)->setParameter('tenant', $slow->toRfc4122())->executeStatement();
        self::assertLessThan($age, $this->record($now)[0]);
    }

    /**
     * @return array{int, int} the age and the number of the failed tenants
     */
    private function record(DateTimeImmutable $now): array
    {
        new ProvisioningMetrics(Globals::meterProvider(), new SystemProvisioningBacklog(self::system()))->record($now);
        Telemetry::flush();

        return [(int) $this->metrics->last(ProvisioningMetrics::AGE), (int) $this->metrics->last(ProvisioningMetrics::FAILED)];
    }

    private static function system(): SystemConnection
    {
        $system = self::getContainer()->get(SystemConnection::class);
        self::assertInstanceOf(SystemConnection::class, $system);

        return $system;
    }

    private static function began(Ulid $tenant, string $time): void
    {
        self::system()->createQueryBuilder()->update('tenant')->set('run_started_at', ':time')->where('tenant_id = :tenant')
            ->setParameter('time', $time)->setParameter('tenant', $tenant->toRfc4122())->executeStatement();
    }
}
