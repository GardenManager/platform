<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

/**
 * Why a record was dead-lettered, the dlq-reason header of contracts/events/dead-letter.headers.schema.json.
 */
enum DeadLetterReason: string
{
    case Undecodable = 'undecodable';
    case SchemaInvalid = 'schema-invalid';
    case RetriesExhausted = 'retries-exhausted';
    case Unprocessable = 'unprocessable';
}
