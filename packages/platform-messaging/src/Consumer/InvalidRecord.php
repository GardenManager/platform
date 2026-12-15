<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use RuntimeException;

/**
 * A record that is no event of its type: not a JSON object with a type, or refused by the schema of the type.
 */
final class InvalidRecord extends RuntimeException
{
    private function __construct(public readonly DeadLetterReason $reason, public readonly string $check, string $message)
    {
        parent::__construct($message);
    }

    public static function undecodable(string $check, string $message): self
    {
        return new self(DeadLetterReason::Undecodable, $check, $message);
    }

    public static function schemaInvalid(string $type, string $violations): self
    {
        return new self(DeadLetterReason::SchemaInvalid, 'schema', sprintf('The event is no valid %s: %s', $type, $violations));
    }
}
