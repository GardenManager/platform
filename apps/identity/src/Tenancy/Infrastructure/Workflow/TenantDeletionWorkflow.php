<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Workflow;

use GardenManager\Platform\Temporal\Workflow\Steps;
use Generator;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV5;
use Temporal\Exception\Failure\TemporalFailure;
use Temporal\Workflow;
use Temporal\Workflow\ReturnType;
use Temporal\Workflow\WorkflowInterface;
use Temporal\Workflow\WorkflowMethod;

/**
 * Removes a tenant that refuses its users since the command that deleted it: its access in OpenFGA, its data in identity,
 * its audit log by the rule of audit, and then its row and a personal organization that is left without a tenant.
 *
 * Until the first data goes, a step that fails for good, or a cancelled run, gives the tenant its status and access back
 * and the run fails. From then on, the point of no return, each step is tried until it succeeds and a cancellation stops
 * nothing. A run that another one replaced ends without a change.
 */
#[WorkflowInterface]
final class TenantDeletionWorkflow
{
    public const string NAME = 'tenant-deletion';

    /** The seconds of an attempt that changes the tuples or a batch of rows. */
    private const int TIMEOUT = 120;

    /**
     * @param UuidV5 $userId the principal id of the user who asked for the deletion
     * @param Ulid   $run    the run of the tenant that this is, by which the tenant refuses the steps of any other
     *
     * @return Generator<mixed, mixed, mixed, bool> whether this run removed the tenant; false when another run took its
     *                                              place
     */
    #[WorkflowMethod(name: self::NAME)]
    #[ReturnType('bool')]
    public function delete(Ulid $tenantId, Ulid $organizationId, UuidV5 $userId, Ulid $run): Generator
    {
        $attempted = Workflow::newActivityStub(TenantDeletionSteps::class, Steps::options(self::TIMEOUT));
        $steps = Workflow::newActivityStub(TenantDeletionSteps::class, Steps::persistentOptions(self::TIMEOUT));
        $audit = Workflow::newActivityStub(AuditLogClosing::class, Steps::persistentOptions()->withTaskQueue(AuditLogClosing::TASK_QUEUE));
        $progress = null;
        try {
            if (true !== yield from Steps::attempt(static fn() => $attempted->deleteAccess($tenantId, $userId, $run))) {
                return false;
            }
            $progress = yield from Steps::attempt(static fn() => $attempted->removeData($tenantId, $userId, $run));
        } catch (TemporalFailure $failure) {
            if (true === yield Workflow::asyncDetached(static fn() => yield $steps->cancel($tenantId, $userId, $run))) {
                throw $failure;
            }
            // The first data is gone, so this run goes on, unless another one took its place.
        }

        return true === yield Workflow::asyncDetached(static function () use ($steps, $audit, $progress, $tenantId, $organizationId, $userId, $run): Generator {
            if (null === $progress) {
                if (true !== yield $steps->deleteAccess($tenantId, $userId, $run)) {
                    return false;
                }
                $progress = DeletionProgress::More;
            }
            while (DeletionProgress::More === $progress) {
                $progress = yield $steps->removeData($tenantId, $userId, $run);
            }
            if (DeletionProgress::Done !== $progress) {
                return false;
            }
            yield $audit->close($tenantId, $userId);
            if (true !== yield $steps->removeTenant($tenantId, $userId, $run)) {
                return false;
            }
            yield $steps->removeOrganization($tenantId, $organizationId, $userId);

            return true;
        });
    }
}
