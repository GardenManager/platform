<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\Log;

use DateTimeImmutable;
use GardenManager\Platform\Observability\Log\JsonLineFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(JsonLineFormatter::class)]
final class JsonLineFormatterTest extends TestCase
{
    public function testARecordIsOneJsonLineWithTheFourFieldsAtTheTopLevel(): void
    {
        $record = new LogRecord(
            new DateTimeImmutable('2026-12-11T10:00:00.123456+00:00'),
            'request',
            Level::Info,
            "Matched route \"home\".\nSecond line.",
            ['route' => 'home'],
            ['trace_id' => '4bf92f3577b34da6a3ce929d0e0e4736', 'span_id' => '00f067aa0ba902b7', 'tenant_id' => null, 'principal_id' => 'fe217bf0-b015-58f6-9a73-8385a26fd1e8', 'other' => 1],
        );

        $line = new JsonLineFormatter()->format($record);

        self::assertStringEndsWith("\n", $line);
        self::assertSame(1, substr_count($line, "\n"));
        self::assertSame(
            '{"datetime":"2026-12-11T10:00:00.123456+00:00","level":"info","channel":"request","message":"Matched route \"home\".\nSecond line.","trace_id":"4bf92f3577b34da6a3ce929d0e0e4736","span_id":"00f067aa0ba902b7","tenant_id":null,"principal_id":"fe217bf0-b015-58f6-9a73-8385a26fd1e8","context":{"route":"home"},"extra":{"other":1}}' . "\n",
            $line,
        );
    }

    public function testAMissingFieldIsWrittenAsNullAndEmptyMapsAsObjects(): void
    {
        $line = new JsonLineFormatter()->format(new LogRecord(new DateTimeImmutable(), 'app', Level::Critical, 'Boom.'));

        $decoded = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame(
            ['datetime', 'level', 'channel', 'message', 'trace_id', 'span_id', 'tenant_id', 'principal_id', 'context', 'extra'],
            array_keys($decoded),
        );
        self::assertSame(['level' => 'critical', 'trace_id' => null, 'span_id' => null, 'tenant_id' => null, 'principal_id' => null], array_intersect_key($decoded, array_flip(['level', 'trace_id', 'span_id', 'tenant_id', 'principal_id'])));
        self::assertStringContainsString('"context":{},"extra":{}', $line);
    }

    public function testABatchIsOneLinePerRecord(): void
    {
        $records = [
            new LogRecord(new DateTimeImmutable(), 'app', Level::Info, 'one'),
            new LogRecord(new DateTimeImmutable(), 'app', Level::Info, 'two'),
        ];

        $lines = new JsonLineFormatter()->formatBatch($records);

        self::assertIsArray($lines);
        self::assertCount(2, $lines);
    }
}
