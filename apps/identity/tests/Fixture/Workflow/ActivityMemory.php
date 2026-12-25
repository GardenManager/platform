<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Counts the activities of a worker process since its kernel booted and since its services were reset.
 */
final class ActivityMemory implements ResetInterface
{
    public readonly string $worker;
    public private(set) int $activities = 0;
    public private(set) int $sinceReset = 0;

    public function __construct()
    {
        $this->worker = bin2hex(random_bytes(8));
    }

    public function count(): void
    {
        ++$this->activities;
        ++$this->sinceReset;
    }

    public function reset(): void
    {
        $this->sinceReset = 0;
    }
}
