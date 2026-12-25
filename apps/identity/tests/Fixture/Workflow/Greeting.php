<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

/**
 * The greeting and the state of the worker process that gave it.
 */
final readonly class Greeting
{
    /**
     * @param string $worker     the kernel of the process
     * @param int    $activities the activities it ran since its kernel booted
     * @param int    $sinceReset the activities it ran since its services were reset
     */
    public function __construct(
        public string $greeting,
        public int $attempt,
        public string $worker,
        public int $activities,
        public int $sinceReset,
    ) {}
}
