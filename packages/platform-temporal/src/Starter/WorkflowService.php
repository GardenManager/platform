<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Starter;

interface WorkflowService
{
    /**
     * Starts the workflow and returns once the service confirmed it: true for a new execution, false when its id runs
     * or has run already.
     *
     * @throws StartRefused       when the service answered that it does not start this workflow
     * @throws ServiceUnavailable when the service gave no answer, which says nothing about this workflow
     */
    public function start(PendingStart $start): bool;
}
