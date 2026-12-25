<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Trace;

/**
 * The attributes of the spans and the metrics of workflows. They hold ids and the names of the code only.
 */
final readonly class SpanAttribute
{
    public const string WORKFLOW_TYPE = 'temporal.workflow.type';
    public const string WORKFLOW_ID = 'temporal.workflow.id';
    public const string RUN_ID = 'temporal.workflow.run_id';
    public const string ACTIVITY_TYPE = 'temporal.activity.type';
    /** The same for every attempt of one activity. */
    public const string ACTIVITY_ID = 'temporal.activity.id';
    public const string ATTEMPT = 'temporal.activity.attempt';
    /** The name of the field in the log lines. */
    public const string TENANT_ID = 'tenant_id';
    public const string OUTCOME = 'outcome';
}
