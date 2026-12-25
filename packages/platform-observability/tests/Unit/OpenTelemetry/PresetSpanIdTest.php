<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\OpenTelemetry;

use GardenManager\Platform\Observability\OpenTelemetry\PresetSpanId;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use OpenTelemetry\API\Globals;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(PresetSpanId::class)]
final class PresetSpanIdTest extends TestCase
{
    private const string ID = '8d4a4b9578f4a42d';

    public function testOnlyTheSpanStartedInTheCallHasTheId(): void
    {
        $spans = RecordedSpans::start();
        try {
            $builder = Globals::tracerProvider()->getTracer('test')->spanBuilder('workflow');

            $preset = PresetSpanId::during(self::ID, static fn(): string => $builder->startSpan()->getContext()->getSpanId());
            $other = $builder->startSpan()->getContext()->getSpanId();
        } finally {
            $spans->stop();
        }

        self::assertSame(self::ID, $preset);
        self::assertNotSame(self::ID, $other);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $other);
    }

    public function testAFailedStartLeavesNoId(): void
    {
        try {
            PresetSpanId::during(self::ID, static fn(): never => throw new RuntimeException('No span.'));
        } catch (RuntimeException) {
        }

        self::assertNotSame(self::ID, new PresetSpanId()->generateSpanId());
    }
}
