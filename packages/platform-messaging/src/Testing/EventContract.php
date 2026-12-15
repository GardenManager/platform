<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Testing;

use GardenManager\Platform\Messaging\Contract\EventSchema;
use InvalidArgumentException;
use stdClass;

final readonly class EventContract
{
    private EventSchema $schema;

    public function __construct(string $directory, string $type)
    {
        $this->schema = new EventSchema($directory, $type);
    }

    public function example(): stdClass
    {
        $event = EventSchema::read($this->schema->example());
        $this->assertProduced($event);

        return $event;
    }

    public function assertProduced(stdClass $event): void
    {
        $violations = $this->schema->violations($event);
        if ($violations !== null) {
            throw new InvalidArgumentException($violations);
        }
    }

    /**
     * Projects the data of the event onto the fields of the schema, as the consumer runtime does, validates it and
     * calls the handler with it.
     *
     * @param callable(stdClass): void $handler
     */
    public function consume(stdClass $event, callable $handler): void
    {
        $known = $this->schema->project($event);
        $this->assertProduced($known);
        $handler($known);
    }
}
