<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Activity;

use Closure;
use GardenManager\Platform\Messaging\Consumer\TransientFailures;
use GardenManager\Platform\Messaging\Outbox\ServedUser;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV5;
use Temporal\Activity;
use Throwable;

/**
 * Runs an activity as one transaction inside a tenant, whose events name the user the workflow works for. A failure
 * reaches the history of the workflow, which keeps it in clear text, as the name of the step and of the exception only;
 * the log has the rest.
 */
final readonly class TenantStep
{
    public function __construct(
        private TenantContext $tenants,
        private TenantTransaction $transaction,
        private ServedUser $servedUser,
        private LoggerInterface $logger,
    ) {}

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     *
     * @throws StepUnavailable when the work failed transiently
     * @throws StepFailed      when it failed otherwise
     */
    public function run(Ulid $tenantId, UuidV5 $user, Closure $work): mixed
    {
        $this->tenants->enter($tenantId);
        $this->servedUser->serve($user);
        try {
            return $this->transaction->run($work);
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
