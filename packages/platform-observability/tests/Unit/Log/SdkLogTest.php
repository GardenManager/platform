<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\Log;

use GardenManager\Platform\Observability\Log\SdkLog;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use OpenTelemetry\SDK\Trace\Span;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(SdkLog::class)]
#[CoversClass(Telemetry::class)]
final class SdkLogTest extends TestCase
{
    private TestHandler $handler;
    private Logger $logger;

    protected function setUp(): void
    {
        $this->handler = new TestHandler();
        $this->logger = new Logger(SdkLog::CHANNEL, [$this->handler]);
        SdkLog::attach($this->logger);
    }

    protected function tearDown(): void
    {
        SdkLog::detach($this->logger);
    }

    public function testTheSdkLogsItsOwnLinesThroughItAtTheirLevel(): void
    {
        $span = Telemetry::tracerProvider(new InMemoryExporter())->getTracer('sdk-log')->spanBuilder('dropping')->startSpan();
        for ($event = 0; $event <= 128; ++$event) {
            $span->addEvent('event ' . $event);
        }

        $span->end();

        $records = $this->handler->getRecords();
        self::assertCount(1, $records);
        $record = $records[0] ?? self::fail('The SDK logged nothing.');
        self::assertSame(Level::Warning, $record->level);
        self::assertSame('Dropped span attributes, links or events', $record->message);
        self::assertSame(1, $record->context['events'] ?? null);
        self::assertSame(Span::class, $record->context['source'] ?? null);
    }

    public function testDetachingAnotherLoggerKeepsTheAttachedOne(): void
    {
        SdkLog::detach(new Logger(SdkLog::CHANNEL));

        new SdkLog()->error('Export failure', ['exception' => new RuntimeException('Export retry limit exceeded')]);

        self::assertTrue($this->handler->hasErrorThatContains('Export failure'));
    }

    public function testTheLoggerAttachedLastTakesTheLinesUntilItIsDetached(): void
    {
        $later = new TestHandler();
        $logger = new Logger(SdkLog::CHANNEL, [$later]);
        SdkLog::attach($logger);

        try {
            new SdkLog()->warning('Dropped log attributes');
        } finally {
            SdkLog::detach($logger);
        }
        new SdkLog()->warning('Dropped span attributes, links or events');

        self::assertSame(['Dropped log attributes'], array_map(static fn(LogRecord $record): string => $record->message, $later->getRecords()));
        self::assertSame(['Dropped span attributes, links or events'], array_map(static fn(LogRecord $record): string => $record->message, $this->handler->getRecords()));
    }

    public function testALoggerDetachedWhileALaterOneIsAttachedLeavesThatOneTheLines(): void
    {
        $later = new TestHandler();
        $logger = new Logger(SdkLog::CHANNEL, [$later]);
        SdkLog::attach($logger);

        try {
            SdkLog::detach($this->logger);
            new SdkLog()->warning('Dropped log attributes');
        } finally {
            SdkLog::detach($logger);
        }

        self::assertTrue($later->hasWarningThatContains('Dropped log attributes'));
        self::assertSame([], $this->handler->getRecords());
    }
}
