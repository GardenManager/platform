<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Observability;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Infrastructure\Observability\TenantRunMetrics;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\SystemRunBacklog;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Platform\Persistence\System\SystemConnection;
use OpenTelemetry\API\Globals;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * The age of the runs of suspensions and resumptions over the rows of every tenant of the test database, which other tests
 * fill too.
 */
#[CoversClass(TenantRunMetrics::class)]
#[CoversClass(SystemRunBacklog::class)]
final class TenantRunMetricsTest extends KernelTestCase
{
    private const string LONG_AGO = '2001-01-01 00:00:00+00:00';
    private const string EARLIER = '2002-01-01 00:00:00+00:00';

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

    public function testTheAgeIsThatOfTheRunThatBeganFirstByItsWorkflowUntilItEnds(): void
    {
        $now = new DateTimeImmutable('2026-12-26 10:00:00+00:00');
        $suspended = StoredTenants::create(self::getContainer(), TenantStatus::Suspended);
        $resumed = StoredTenants::create(self::getContainer());
        $deleted = StoredTenants::create(self::getContainer(), TenantStatus::Deleting);
        $this->change($suspended, self::LONG_AGO, null);
        $this->change($resumed, self::EARLIER, null);
        $this->change($deleted, self::EARLIER, null);

        self::assertSame(['tenant-suspension' => self::seconds(self::LONG_AGO, $now), 'tenant-resumption' => self::seconds(self::EARLIER, $now), 'tenant-deletion' => self::seconds(self::EARLIER, $now)], $this->record($now));

        $this->change($suspended, self::LONG_AGO, self::EARLIER);
        $this->change($resumed, self::LONG_AGO, self::EARLIER);
        $this->change($deleted, self::LONG_AGO, self::EARLIER);
        foreach ($this->record($now) as $age) {
            self::assertLessThan(self::seconds(self::EARLIER, $now), $age);
        }
    }

    /**
     * @return array<string, int> the age by the type of the workflow
     */
    private function record(DateTimeImmutable $now): array
    {
        new TenantRunMetrics(Globals::meterProvider(), new SystemRunBacklog($this->system()))->record($now);
        Telemetry::flush();
        $ages = [];
        foreach ($this->metrics->points(TenantRunMetrics::AGE) as ['value' => $value, 'attributes' => $attributes]) {
            self::assertIsString($attributes['temporal.workflow.type'] ?? null);
            $ages[$attributes['temporal.workflow.type']] = (int) $value;
        }

        return $ages;
    }

    private static function seconds(string $since, DateTimeImmutable $now): int
    {
        return $now->getTimestamp() - new DateTimeImmutable($since)->getTimestamp();
    }

    private function change(Ulid $tenant, string $startedAt, ?string $endedAt): void
    {
        $this->system()->createQueryBuilder()->update('tenant')->set('run_started_at', ':started')->set('run_ended_at', ':ended')->where('tenant_id = :tenant')
            ->setParameter('started', $startedAt)->setParameter('ended', $endedAt)->setParameter('tenant', $tenant->toRfc4122())->executeStatement();
    }

    private function system(): SystemConnection
    {
        $system = self::getContainer()->get(SystemConnection::class);
        self::assertInstanceOf(SystemConnection::class, $system);

        return $system;
    }
}
