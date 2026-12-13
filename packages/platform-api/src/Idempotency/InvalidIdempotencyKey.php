<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Idempotency;

use GardenManager\Platform\Api\Exception\ProblemException;

final class InvalidIdempotencyKey extends ProblemException
{
    public static function malformed(): self
    {
        return new self(sprintf(
            'An idempotency key is 1 to %d visible ASCII characters, such as a UUID.',
            IdempotencyKeys::MAX_KEY_LENGTH,
        ));
    }

    public function type(): string
    {
        return 'idempotency-key-invalid';
    }

    public function title(): string
    {
        return 'Invalid idempotency key';
    }

    public function status(): int
    {
        return 400;
    }
}
