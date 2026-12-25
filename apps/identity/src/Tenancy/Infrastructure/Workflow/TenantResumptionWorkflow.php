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
 * Writes the access of the users of a resumed tenant to OpenFGA and then tells other services. Nothing is undone: a step
 * is tried until it succeeds, unless a suspension or another run took the place of this one.
 */
#[WorkflowInterface]
final class TenantResumptionWorkflow
{
    public const string NAME = 'tenant-resumption';

    /**
     * @param UuidV5 $operatorId the principal id of the user who asked for the resumption
     * @param Ulid   $run        the run of the tenant that this is, by which the tenant refuses the steps of any other
     *
     * @return Generator<mixed, mixed, mixed, bool> whether this run finished the resumption; false when another run took its
     *                                              place
     */
    #[WorkflowMethod(name: self::NAME)]
    #[ReturnType('bool')]
    public function resume(Ulid $tenantId, UuidV5 $operatorId, Ulid $run): Generator
    {
        $steps = Workflow::newActivityStub(TenantResumptionSteps::class, Steps::persistentOptions());
        if (true !== yield $steps->restoreAccess($tenantId, $operatorId, $run)) {
            return false;
        }

        return true === yield $steps->end($tenantId, $operatorId, $run);
    }
}
