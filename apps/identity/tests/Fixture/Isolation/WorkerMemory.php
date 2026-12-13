<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Isolation;

use Symfony\Component\Uid\Ulid;

/**
 * What the worker that runs the isolation probe served before: a service without kernel.reset, so it lives as long
 * as the kernel of a worker does. Dev and test environments only.
 */
final class WorkerMemory
{
    public readonly string $worker;
    private int $requests = 0;
    private ?Ulid $previousTenant = null;

    public function __construct()
    {
        $this->worker = bin2hex(random_bytes(8));
    }

    /**
     * Counts a request of the tenant and returns the tenant of the worker's request before it.
     *
     * @return array{int, Ulid|null} the number of the request in the worker and the tenant before it
     */
    public function serve(Ulid $tenantId): array
    {
        $previous = $this->previousTenant;
        $this->previousTenant = $tenantId;

        return [++$this->requests, $previous];
    }
}
