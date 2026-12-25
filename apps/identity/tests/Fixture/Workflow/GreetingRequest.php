<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

final readonly class GreetingRequest
{
    /**
     * @param int $failures how many attempts of the activity fail before one succeeds
     * @param int $seconds  how long the activity takes
     */
    public function __construct(
        public string $name,
        public int $failures = 0,
        public int $seconds = 0,
    ) {}
}
