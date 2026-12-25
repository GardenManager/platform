<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Trace;

use Error;
use Temporal\Exception\OutOfContextException;
use Temporal\Workflow;
use WeakMap;

/**
 * The runs whose workflows are in the memory of this process, each for as long as its workflow is.
 */
final readonly class WorkflowRuns
{
    /** @var WeakMap<object, WorkflowRun> by the object of the workflow */
    private WeakMap $runs;

    public function __construct()
    {
        $this->runs = new WeakMap();
    }

    /**
     * Keeps the run of the workflow whose code is running.
     */
    public function start(WorkflowRun $run): void
    {
        $this->runs[Workflow::getInstance()] = $run;
    }

    /**
     * The run of the workflow whose code is running, or null outside the code of a workflow, whose object may be gone
     * already.
     */
    public function current(): ?WorkflowRun
    {
        if (0 === count($this->runs)) {
            return null;
        }
        try {
            return $this->runs[Workflow::getInstance()] ?? null;
        } catch (OutOfContextException|Error) {
            return null;
        }
    }
}
