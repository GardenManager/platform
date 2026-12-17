<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\DeadLetter;

use DateTimeImmutable;
use GardenManager\Platform\Messaging\Consumer\DeadLetter;
use GardenManager\Platform\Messaging\Consumer\DeadLetterReason;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\DeadLetter\DeadLetterRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DeadLetterRecord::class)]
final class DeadLetterRecordTest extends TestCase
{
    public function testItReadsTheDlqHeadersAndGivesTheHeadersOfTheOriginalRecordWithoutThem(): void
    {
        $original = new Record('audit.events.v1', 2, 41, 'key', '{}', ['traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01', 'content-type' => 'application/cloudevents+json; charset=UTF-8']);
        $headers = new DeadLetter(DeadLetterReason::RetriesExhausted, \Doctrine\DBAL\Exception\DriverException::class, "SQLSTATE[23514]: Check violation\nDETAIL: a row", 5, 'audit.entries', new DateTimeImmutable('2026-12-17T10:00:00Z'))->headers($original);

        $letter = new DeadLetterRecord(new Record('audit.events.v1.dlq', 1, 3, 'key', '{}', $headers));

        self::assertSame('audit.events.v1', $letter->originTopic());
        self::assertSame('audit.entries', $letter->group());
        self::assertSame(DeadLetterReason::RetriesExhausted, $letter->reason());
        self::assertSame('SQLSTATE[23514]: Check violation', $letter->message());
        self::assertSame($original->headers, $letter->originalHeaders());
    }

    public function testARecordWithoutDlqHeadersNamesNothing(): void
    {
        $letter = new DeadLetterRecord(new Record('audit.events.v1.dlq', 0, 0, null, null, ['dlq-reason' => 'lost', 'traceparent' => 'x']));

        self::assertNull($letter->originTopic());
        self::assertNull($letter->group());
        self::assertNull($letter->reason());
        self::assertSame('', $letter->message());
        self::assertSame(['traceparent' => 'x'], $letter->originalHeaders());
    }
}
