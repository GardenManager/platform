<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture;

use GardenManager\Platform\Api\Exception\ProblemException;

final class ServerSideProblem extends ProblemException
{
    public function type(): string
    {
        return 'server-side';
    }

    public function title(): string
    {
        return 'Server side';
    }

    public function status(): int
    {
        return 503;
    }
}
