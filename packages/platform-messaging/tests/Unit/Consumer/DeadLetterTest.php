<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\Consumer;

use DateTimeImmutable;
use GardenManager\Platform\Messaging\Consumer\DeadLetter;
use GardenManager\Platform\Messaging\Consumer\DeadLetterReason;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\Contract\EventSchema;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DeadLetter::class)]
final class DeadLetterTest extends TestCase
{
    public function testTheHeadersKeepThoseOfTheRecordAndFollowTheContract(): void
    {
        $record = new Record('audit.events.v1', 2, 41, 'key', 'value', [
            'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            'dlq-reason' => 'from an earlier dead letter',
        ]);
        $letter = new DeadLetter(DeadLetterReason::RetriesExhausted, 'RuntimeException', 'It failed.', 5, 'audit.ingest', new DateTimeImmutable('2026-12-15T10:00:00.250+01:00'));

        $headers = $letter->headers($record);

        self::assertSame([
            'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            'dlq-reason' => 'retries-exhausted',
            'dlq-topic' => 'audit.events.v1',
            'dlq-partition' => '2',
            'dlq-offset' => '41',
            'dlq-group' => 'audit.ingest',
            'dlq-error' => 'RuntimeException',
            'dlq-message' => 'It failed.',
            'dlq-attempts' => '5',
            'dlq-time' => '2026-12-15T10:00:00.250+01:00',
        ], $headers);
        $schema = EventSchema::read(dirname(__DIR__, 5) . '/contracts/events/dead-letter.headers.schema.json');
        self::assertTrue(new Validator()->validate((object) $headers, $schema)->isValid());
    }

    public function testTheMessageKeepsItsFirstLineWithoutTheValuesOfTheRow(): void
    {
        $message = "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"person_email\"\nDETAIL:  Key (email)=(someone@example.com) already exists.";
        $letter = new DeadLetter(DeadLetterReason::RetriesExhausted, \Doctrine\DBAL\Exception\UniqueConstraintViolationException::class, $message, 5, 'audit.ingest', new DateTimeImmutable());

        self::assertSame('SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "person_email"', $letter->headers(new Record('audit.events.v1', 0, 0, null, null))['dlq-message'] ?? null);
    }

    public function testAMessageIsCutToItsLimitWithoutBreakingACharacter(): void
    {
        $letter = new DeadLetter(DeadLetterReason::SchemaInvalid, 'schema', str_repeat('é', 1000), 0, 'audit.ingest', new DateTimeImmutable());

        $message = $letter->headers(new Record('audit.events.v1', 0, 0, null, null))['dlq-message'] ?? '';

        self::assertSame(1024, strlen($message));
        self::assertTrue(mb_check_encoding($message, 'UTF-8'));
    }
}
