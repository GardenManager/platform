<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture\Concurrency;

use GardenManager\Platform\Api\Concurrency\ExpectedVersion;
use GardenManager\Platform\Api\Exception\VersionStale;
use Symfony\Component\HttpFoundation\Response;

/**
 * Changes a plant whose version is 3.
 */
final readonly class ChangePlantController
{
    public const int VERSION = 3;

    public function __construct(
        private ExpectedVersion $expected,
    ) {}

    public function __invoke(): Response
    {
        VersionStale::unlessCurrent($this->expected->get(), self::VERSION);

        return new Response(status: 204);
    }
}
