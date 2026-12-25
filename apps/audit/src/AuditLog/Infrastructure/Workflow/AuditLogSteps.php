<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Workflow;

use GardenManager\Audit\AuditLog\Application\Command\CloseAuditLogCommand;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\AuditEventEntries;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Temporal\Activity\TenantStep;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV5;
use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;

/**
 * The step of audit in the workflow tenant-deletion of identity, which calls it by the name and the arguments of its
 * interface AuditLogClosing.
 */
#[ActivityInterface(prefix: 'audit-log.')]
final readonly class AuditLogSteps
{
    public function __construct(
        private TenantStep $step,
        private CommandBus $commands,
    ) {}

    /**
     * @param UuidV5 $userId the principal id of the user who asked for the deletion
     *
     * @return Ulid the id of the tenant
     */
    #[ActivityMethod(name: 'close')]
    public function close(Ulid $tenantId, UuidV5 $userId): Ulid
    {
        return $this->step->run($tenantId, $userId, function () use ($tenantId): Ulid {
            $this->commands->dispatch(new CloseAuditLogCommand(Principal::service(AuditEventEntries::SERVICE), $tenantId));

            return $tenantId;
        });
    }
}
