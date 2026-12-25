<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Workflow;

use GardenManager\Platform\Temporal\Workflow\Steps;
use Generator;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV5;
use Temporal\Workflow;
use Temporal\Workflow\ReturnType;
use Temporal\Workflow\WorkflowInterface;
use Temporal\Workflow\WorkflowMethod;

/**
 * Deletes the access of the users of a suspended tenant in OpenFGA and then tells other services. The tenant refuses its
 * users since the command that suspended it, so nothing is undone: a step is tried until it succeeds, unless a resumption
 * or another run took the place of this one.
 */
#[WorkflowInterface]
final class TenantSuspensionWorkflow
{
    public const string NAME = 'tenant-suspension';

    /**
     * @param UuidV5 $operatorId the principal id of the user who asked for the suspension
     * @param Ulid   $run        the run of the tenant that this is, by which the tenant refuses the steps of any other
     *
     * @return Generator<mixed, mixed, mixed, bool> whether this run finished the suspension; false when another run took its
     *                                              place
     */
    #[WorkflowMethod(name: self::NAME)]
    #[ReturnType('bool')]
    public function suspend(Ulid $tenantId, UuidV5 $operatorId, Ulid $run): Generator
    {
        $steps = Workflow::newActivityStub(TenantSuspensionSteps::class, Steps::persistentOptions());
        if (true !== yield $steps->deleteAccess($tenantId, $operatorId, $run)) {
            return false;
        }

        return true === yield $steps->end($tenantId, $operatorId, $run);
    }
}
