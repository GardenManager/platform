<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use DateMalformedStringException;
use DateTimeImmutable;
use GardenManager\Platform\Messaging\Contract\EventSchema;
use JsonException;
use LogicException;
use stdClass;
use Symfony\Component\Uid\Ulid;

/**
 * Turns a record into the event its handler receives: a structured CloudEvent whose data it projects onto the fields
 * of the schema of its type before it validates the event, so a newer producer may add optional fields.
 */
final readonly class EventDecoder
{
    /**
     * @var array<string, EventSchema> by event type
     */
    private array $schemas;

    public function __construct(string $contracts, EventHandlers $handlers)
    {
        $schemas = [];
        foreach ($handlers->types() as $type) {
            $schemas[$type] = new EventSchema($contracts, $type);
        }
        $this->schemas = $schemas;
    }

    /**
     * The event of the record, or its type when no handler takes the type.
     *
     * @throws InvalidRecord when the record is no JSON object with a type, or no valid event of its type
     */
    public function decode(Record $record): ConsumedEvent|string
    {
        $event = self::object($record);
        $type = $event->type ?? null;
        if (!is_string($type) || '' === $type) {
            throw InvalidRecord::undecodable('type', 'The event has no type.');
        }
        $schema = $this->schemas[$type] ?? null;
        if (null === $schema) {
            return $type;
        }
        $known = $schema->project($event);
        $violations = $schema->violations($known);
        if (null !== $violations) {
            throw InvalidRecord::schemaInvalid($type, $violations);
        }
        $version = $known->aggregateversion ?? null;
        $tenant = $known->tenant ?? null;
        $onBehalfOf = $known->onbehalfof ?? null;
        $time = $known->time ?? null;
        $data = $known->data ?? null;

        return new ConsumedEvent(
            Ulid::fromString(self::text($known, 'id')),
            $type,
            is_string($tenant) ? Ulid::fromString($tenant) : null,
            Ulid::fromString(self::text($known, 'subject')),
            is_int($version) ? $version : 0,
            self::text($known, 'actor'),
            is_string($onBehalfOf) ? $onBehalfOf : null,
            self::text($known, 'traceparent'),
            is_string($time) ? self::time($type, $time) : null,
            $data instanceof stdClass ? $data : new stdClass(),
            $record,
        );
    }

    private static function object(Record $record): stdClass
    {
        if (null === $record->value || '' === $record->value) {
            throw InvalidRecord::undecodable('json', 'The record has no value.');
        }
        try {
            $event = json_decode($record->value, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw InvalidRecord::undecodable('json', 'The value is not JSON: ' . $exception->getMessage());
        }
        if (!$event instanceof stdClass) {
            throw InvalidRecord::undecodable('json', 'The value is not a JSON object.');
        }

        return $event;
    }

    /**
     * The time of the envelope, which the schema checked as RFC 3339.
     *
     * @throws InvalidRecord when PHP cannot read it
     */
    private static function time(string $type, string $time): DateTimeImmutable
    {
        try {
            return new DateTimeImmutable($time);
        } catch (DateMalformedStringException $exception) {
            throw InvalidRecord::schemaInvalid($type, json_encode(['/time' => [$exception->getMessage()]], JSON_THROW_ON_ERROR));
        }
    }

    /**
     * A string attribute of an event the schema of its type validated, which requires it.
     */
    private static function text(stdClass $event, string $name): string
    {
        $value = $event->{$name} ?? null;

        return is_string($value) ? $value : throw new LogicException(sprintf('The schema let an event without "%s" pass.', $name));
    }
}
