<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Activity;

use GardenManager\Platform\Messaging\Consumer\TransientFailures;
use Psr\Log\LoggerInterface;
use Temporal\Activity;
use Temporal\Exception\Client\ActivityCompletionException;
use Temporal\Interceptor\ActivityInbound\ActivityInput;
use Temporal\Interceptor\ActivityInboundInterceptor;
use Throwable;

/**
 * Lets a failure of an activity reach the history of its workflow, which keeps it in clear text, as StepUnavailable or
 * StepFailed, with the names of the step and of the exception only; the log has the rest.
 */
final readonly class ActivityFailureInterceptor implements ActivityInboundInterceptor
{
    public function __construct(
        private LoggerInterface $logger,
    ) {}

    /**
     * @throws StepUnavailable when the activity failed transiently
     * @throws StepFailed      when it failed otherwise
     */
    public function handleActivityInbound(ActivityInput $input, callable $next): mixed
    {
        try {
            return $next($input);
        } catch (ActivityCompletionException $end) {
            // How a heartbeat tells an activity that it is cancelled, paused or reset; it names ids only.
            throw $end;
        } catch (Throwable $failure) {
            $transient = TransientFailures::include($failure);
            $activity = Activity::getInfo();
            $this->logger->warning('The step {step} of the workflow {workflow_id} failed on attempt {attempt}.', [
                'step' => $activity->type->name,
                'workflow_id' => $activity->workflowExecution?->getID(),
                'attempt' => $activity->attempt,
                'transient' => $transient,
                'exception' => $failure,
            ]);

            throw $transient ? new StepUnavailable($activity->type->name, $failure::class) : new StepFailed($activity->type->name, $failure::class);
        }
    }
}
