<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\Testing;

use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Metrics\Noop\NoopMeterProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RecordedMetrics::class)]
final class RecordedMetricsTest extends TestCase
{
    public function testItRecordsTheValuesOfEachFlushUntilStopped(): void
    {
        $metrics = RecordedMetrics::start();
        try {
            $gauge = Globals::meterProvider()->getMeter('test')->createGauge('work.backlog');
            self::assertNull($metrics->last('work.backlog'));

            $gauge->record(3);
            Telemetry::flush();
            $gauge->record(5);
            Telemetry::flush();

            self::assertSame([3, 5], $metrics->values('work.backlog'));
            self::assertSame(5, $metrics->last('work.backlog'));
            self::assertSame([], $metrics->values('work.other'));
        } finally {
            $metrics->stop();
        }

        self::assertInstanceOf(NoopMeterProvider::class, Globals::meterProvider());
    }

    public function testInARequestWorkerItRecordsWhatEachFlushAdded(): void
    {
        $metrics = RecordedMetrics::startInRequestWorker();
        try {
            $counter = Globals::meterProvider()->getMeter('test')->createCounter('work.done');
            $counter->add(3);
            Telemetry::flush();
            Telemetry::flush();
            $counter->add(2);
            Telemetry::flush();

            self::assertSame([3, 2], $metrics->values('work.done'));
        } finally {
            $metrics->stop();
        }
    }

    public function testThePointsOfTheLastFlushCarryTheirAttributes(): void
    {
        $metrics = RecordedMetrics::start();
        try {
            $counter = Globals::meterProvider()->getMeter('test')->createCounter('work.done');
            self::assertSame([], $metrics->points('work.done'));

            $counter->add(1, ['outcome' => 'handled']);
            Telemetry::flush();
            $counter->add(2, ['outcome' => 'handled']);
            $counter->add(1, ['outcome' => 'ignored']);
            Telemetry::flush();

            self::assertSame([
                ['value' => 3, 'attributes' => ['outcome' => 'handled']],
                ['value' => 1, 'attributes' => ['outcome' => 'ignored']],
            ], $metrics->points('work.done'));
        } finally {
            $metrics->stop();
        }
    }
}
