<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Outbox;

use GardenManager\Platform\Api\Exception\ProblemException;

/**
 * An event larger than platform_messaging.max_event_bytes, which the relay could not publish; it fails the command
 * that emits it, so nothing of the command commits.
 */
final class EventTooLarge extends ProblemException
{
    public function __construct(string $type, int $bytes, int $limit)
    {
        parent::__construct(
            sprintf('The request would emit an event of %d bytes, more than the limit of %d bytes.', $bytes, $limit),
            ['event_type' => $type, 'bytes' => $bytes, 'limit' => $limit],
        );
    }

    public function type(): string
    {
        return 'event-too-large';
    }

    public function title(): string
    {
        return 'Event too large';
    }

    public function status(): int
    {
        return 422;
    }
}
