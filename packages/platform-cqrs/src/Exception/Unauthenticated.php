<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;

final class Unauthenticated extends ProblemException
{
    public function type(): string
    {
        return 'unauthenticated';
    }

    public function title(): string
    {
        return 'Unauthenticated';
    }

    public function status(): int
    {
        return 401;
    }
}
