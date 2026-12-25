<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\OpenTelemetry;

use GardenManager\Platform\Observability\OpenTelemetry\ExceptionTypesOnly;
use GardenManager\Platform\Observability\OpenTelemetry\SpanWithExceptionTypes;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use LogicException;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ExceptionTypesOnly::class)]
#[CoversClass(SpanWithExceptionTypes::class)]
final class ExceptionTypesOnlyTest extends TestCase
{
    private const string MESSAGE = "SQLSTATE[23505]: Unique violation\nDETAIL:  Key (email)=(jo@example.com) already exists.";

    public function testAnExceptionLeavesItsClassAndTheAttributesItWasRecordedWith(): void
    {
        $exception = new LogicException(self::MESSAGE, previous: new RuntimeException('jo@example.com'));

        [$span, $dump] = self::exported(static function (SpanInterface $span) use ($exception): void {
            $span->setAttribute('temporal.activity.attempt', 2);
            $span->recordException($exception, ['consumer.attempt' => 3]);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
        });

        $event = $span->getEvents()[0] ?? null;
        self::assertNotNull($event);
        self::assertSame('exception', $event->getName());
        self::assertGreaterThanOrEqual($span->getStartEpochNanos(), $event->getEpochNanos());
        self::assertSame(['exception.type' => LogicException::class, 'consumer.attempt' => 3], $event->getAttributes()->toArray());
        self::assertSame([StatusCode::STATUS_ERROR, LogicException::class], [$span->getStatus()->getCode(), $span->getStatus()->getDescription()]);
        self::assertSame(2, $span->getAttributes()->get('temporal.activity.attempt'));
        self::assertStringNotContainsString('example.com', $dump);
    }

    public function testAStatusThatIsNoMessageOfAnExceptionStays(): void
    {
        [$span] = self::exported(static function (SpanInterface $span): void {
            $span->recordException(new LogicException(self::MESSAGE));
            $span->setStatus(StatusCode::STATUS_ERROR, 'dead-lettered: retries exhausted');
        });

        self::assertSame('dead-lettered: retries exhausted', $span->getStatus()->getDescription());
    }

    public function testASpanKeepsItsPlaceAndTimes(): void
    {
        $spans = RecordedSpans::start();
        try {
            $tracer = Globals::tracerProvider()->getTracer('test');
            $parent = $tracer->spanBuilder('parent')->startSpan();
            $scope = $parent->activate();
            $child = $tracer->spanBuilder('child')->setStartTimestamp(1_000)->startSpan();
            $child->recordException(new LogicException(self::MESSAGE));
            $child->end(3_000);
            $scope->detach();
            $parent->end();
            Telemetry::flush();
            [$exported] = $spans->spans() + [null];
        } finally {
            $spans->stop();
        }

        self::assertInstanceOf(SpanWithExceptionTypes::class, $exported);
        self::assertSame(['child', 1_000, 3_000, true], [$exported->getName(), $exported->getStartEpochNanos(), $exported->getEndEpochNanos(), $exported->hasEnded()]);
        self::assertSame($child->getContext()->getSpanId(), $exported->getSpanId());
        self::assertSame($child->getContext(), $exported->getContext());
        self::assertSame([$parent->getContext()->getTraceId(), $parent->getContext()->getSpanId()], [$exported->getTraceId(), $exported->getParentSpanId()]);
        self::assertSame($parent->getContext()->getSpanId(), $exported->getParentContext()->getSpanId());
        self::assertSame('test', $exported->getInstrumentationScope()->getName());
        self::assertSame([[], 0, 0], [$exported->getLinks(), $exported->getTotalDroppedEvents(), $exported->getTotalDroppedLinks()]);
    }

    /**
     * @param callable(SpanInterface): void $record
     *
     * @return array{SpanDataInterface, string} the exported span, and everything it carries
     */
    private static function exported(callable $record): array
    {
        $spans = RecordedSpans::start();
        try {
            $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('INSERT')->startSpan();
            $record($span);
            $span->end();
            Telemetry::flush();
            $exported = $spans->spans()[0] ?? null;
            self::assertNotNull($exported);

            return [$exported, $spans->dump()];
        } finally {
            $spans->stop();
        }
    }
}
