<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Workflow;

use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV5;
use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;

/**
 * The activity that the worker of audit runs on its own task queue, which this service only calls: the class
 * AuditLogSteps of audit has the same prefix, name and arguments.
 */
#[ActivityInterface(prefix: 'audit-log.')]
interface AuditLogClosing
{
    /** The task queue of the worker of audit. */
    public const string TASK_QUEUE = 'audit';

    /**
     * Applies the rule of audit for the log of a tenant that is being deleted.
     *
     * @return Ulid the id of the tenant
     */
    #[ActivityMethod(name: 'close')]
    public function close(Ulid $tenantId, UuidV5 $userId): Ulid;
}
