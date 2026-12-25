<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Starter;

/**
 * A workflow that a committed command asked for and Temporal has not confirmed yet.
 */
final readonly class PendingStart
{
    /**
     * @param string       $id          in its RFC 4122 form
     * @param string       $tenantId    its ULID
     * @param list<string> $input       the arguments of the workflow
     * @param string       $traceparent the trace context of the command
     * @param int          $refusals    how often Temporal refused it
     */
    public function __construct(
        public int $position,
        public string $id,
        public string $tenantId,
        public string $workflowType,
        public string $workflowId,
        public string $taskQueue,
        public array $input,
        public string $traceparent,
        public int $refusals = 0,
    ) {}
}
