<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Concurrency;

use GardenManager\Platform\Api\Exception\ProblemException;

final class IfMatchMissing extends ProblemException
{
    public static function ofRequest(): self
    {
        return new self('This request needs the header If-Match with the ETag that the resource was read with; "*" names no version.');
    }

    public function type(): string
    {
        return 'if-match-missing';
    }

    public function title(): string
    {
        return 'If-Match missing';
    }

    public function status(): int
    {
        return 428;
    }
}
