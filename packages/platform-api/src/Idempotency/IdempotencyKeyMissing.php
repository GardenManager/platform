<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Idempotency;

use GardenManager\Platform\Api\Exception\ProblemException;

final class IdempotencyKeyMissing extends ProblemException
{
    public static function ofRequest(): self
    {
        return new self(sprintf(
            'This request needs the header %s with a new key, such as a UUID, which its repetitions send again.',
            IdempotencyKeys::HEADER,
        ));
    }

    public function type(): string
    {
        return 'idempotency-key-missing';
    }

    public function title(): string
    {
        return 'Idempotency key missing';
    }

    public function status(): int
    {
        return 400;
    }
}
