<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Idempotency;

use GardenManager\Platform\Api\Exception\ProblemException;

/**
 * The idempotency key names an earlier request of the principal with another method, path or body.
 */
final class IdempotencyKeyReused extends ProblemException
{
    public static function forAnotherRequest(string $key): self
    {
        return new self(
            sprintf('The idempotency key "%s" was used for another request; send a new key with each new request.', $key),
            ['idempotency_key' => $key],
        );
    }

    public function type(): string
    {
        return 'idempotency-key-reused';
    }

    public function title(): string
    {
        return 'Idempotency key reused';
    }

    public function status(): int
    {
        return 422;
    }
}
