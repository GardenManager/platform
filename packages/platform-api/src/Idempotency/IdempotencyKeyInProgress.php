<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Idempotency;

use GardenManager\Platform\Api\Exception\ProblemException;
use Throwable;

/**
 * Another request with the idempotency key did not end while this one waited for it.
 */
final class IdempotencyKeyInProgress extends ProblemException
{
    public static function key(string $key, Throwable $previous): self
    {
        return new self(
            sprintf('A request with the idempotency key "%s" is still in progress; repeat this one with the same key in a moment.', $key),
            ['idempotency_key' => $key],
            $previous,
        );
    }

    public function type(): string
    {
        return 'idempotency-key-in-progress';
    }

    public function title(): string
    {
        return 'Request in progress';
    }

    public function status(): int
    {
        return 409;
    }
}
