<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Workflow;

use GardenManager\Platform\Temporal\Workflow\Steps;
use Generator;
use Temporal\Exception\Failure\TemporalFailure;
use Temporal\Workflow;
use Temporal\Workflow\ReturnType;
use Temporal\Workflow\Saga;
use Temporal\Workflow\WorkflowInterface;
use Temporal\Workflow\WorkflowMethod;

/**
 * Gives a new tenant its owner, its default roles and their access in OpenFGA, and then activates it. A step that fails
 * for good, or a cancelled run, undoes the steps before it in reverse order and leaves the tenant failed, and the run
 * failed too. Each compensation is registered before its step, which may have done its work and failed all the same.
 */
#[WorkflowInterface]
final class TenantProvisioningWorkflow
{
    public const string NAME = 'tenant-provisioning';

    /**
     * @param string $founderId the principal id of the user who asked for the tenant
     *
     * @return Generator<mixed, mixed, mixed, mixed> whether this run provisioned the tenant; false when the tenant was
     *                                               not to be provisioned any more
     */
    #[WorkflowMethod(name: self::NAME)]
    #[ReturnType('bool')]
    public function provision(string $tenantId, string $founderId): Generator
    {
        $steps = Workflow::newActivityStub(TenantProvisioningSteps::class, Steps::options());
        $undo = Workflow::newActivityStub(TenantProvisioningSteps::class, Steps::compensationOptions());
        $saga = new Saga();
        try {
            $saga->addCompensation(static fn() => $undo->fail($tenantId, $founderId));
            if (true !== yield from Steps::attempt(static fn() => $steps->createOwner($tenantId, $founderId))) {
                return false;
            }
            $saga->addCompensation(static fn() => $undo->revokeAccess($tenantId, $founderId));
            yield from Steps::attempt(static fn() => $steps->grantAccess($tenantId, $founderId));
            $saga->addCompensation(static fn() => $undo->removeDefaultRoles($tenantId, $founderId));
            yield from Steps::attempt(static fn() => $steps->createDefaultRoles($tenantId, $founderId));
            yield from Steps::attempt(static fn() => $steps->grantAccess($tenantId, $founderId));
            yield from Steps::attempt(static fn() => $steps->activate($tenantId, $founderId));

            return true;
        } catch (TemporalFailure $failure) {
            yield $saga->compensate();

            throw $failure;
        }
    }
}
