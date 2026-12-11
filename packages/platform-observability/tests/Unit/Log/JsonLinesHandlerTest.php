<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\Log;

use DateTimeImmutable;
use GardenManager\Platform\Observability\Log\HealthCheckRequests;
use GardenManager\Platform\Observability\Log\JsonLineFormatter;
use GardenManager\Platform\Observability\Log\JsonLinesHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

#[CoversClass(JsonLinesHandler::class)]
#[CoversClass(HealthCheckRequests::class)]
final class JsonLinesHandlerTest extends TestCase
{
    public function testRecordsFromTheLevelOnAreWrittenAsJsonLines(): void
    {
        $stream = $this->stream();
        $handler = new JsonLinesHandler('info', stream: $stream);

        $handler->handle($this->record(Level::Debug));
        $handler->handle($this->record(Level::Info));
        $handler->handle($this->record(Level::Error));

        $lines = explode("\n", rtrim((string) stream_get_contents($stream, -1, 0), "\n"));
        self::assertCount(2, $lines);
        self::assertInstanceOf(JsonLineFormatter::class, $handler->getFormatter());
        foreach ($lines as $line) {
            self::assertIsArray(json_decode($line, true, flags: \JSON_THROW_ON_ERROR));
        }
    }

    public function testAHealthCheckWritesOnlyWarningsAndAbove(): void
    {
        $requests = new RequestStack([Request::create('/health/ready')]);
        $handler = new JsonLinesHandler('debug', new HealthCheckRequests($requests), $this->stream());

        self::assertFalse($handler->isHandling($this->record(Level::Info)));
        self::assertFalse($handler->isHandling($this->record(Level::Notice)));
        self::assertTrue($handler->isHandling($this->record(Level::Warning)));

        $requests->pop();
        $requests->push(Request::create('/v1/me'));
        self::assertTrue($handler->isHandling($this->record(Level::Info)));
    }

    public function testAGivenStreamStaysOpenForARecordAfterTheClose(): void
    {
        $stream = $this->stream();
        $handler = new JsonLinesHandler('info', stream: $stream);

        $handler->close();
        $handler->handle($this->record(Level::Info));

        self::assertSame(1, substr_count((string) stream_get_contents($stream, -1, 0), "\n"));
    }

    public function testWithoutAStreamItWritesToTheStandardErrorOfTheConsole(): void
    {
        self::assertSame('php://stderr', new JsonLinesHandler('info')->getUrl());
    }

    /**
     * @return resource
     */
    private function stream()
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);

        return $stream;
    }

    private function record(Level $level): LogRecord
    {
        return new LogRecord(new DateTimeImmutable(), 'app', $level, 'message');
    }
}
