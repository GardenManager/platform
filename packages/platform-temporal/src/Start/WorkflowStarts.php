<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Start;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use GardenManager\Platform\Messaging\Outbox\CommandScope;
use GardenManager\Platform\Messaging\Outbox\EventTrace;
use GardenManager\Platform\Tenancy\TenantContext;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV5;

/**
 * Asks for the start of a workflow in the transaction of a command: the row commits with the changes of the command,
 * and the starter of the service then starts the workflow. A workflow id runs once: another start of an id that runs or
 * has run does nothing.
 */
final readonly class WorkflowStarts
{
    public const int MAX_LENGTH = 255;

    public function __construct(
        private Connection $connection,
        private CommandScope $commands,
        private TenantContext $tenants,
        private EventTrace $trace,
        private string $taskQueue,
    ) {}

    /**
     * Starts a workflow of the tenant $tenantId, also from outside any tenant, as the command that creates the tenant
     * does; inside a tenant only one of that tenant.
     *
     * @param string      $workflowType the name of the workflow, lowercase words joined by hyphens
     * @param string      $workflowId   names one run of the process and is the same for the same run: the type and one
     *                                  or more segments, such as tenant-provisioning/{tenantId}
     * @param Ulid|UuidV5 ...$input     the arguments of the workflow method in order, each passed as its text
     */
    public function enqueue(Ulid $tenantId, string $workflowType, string $workflowId, Ulid|UuidV5 ...$input): Ulid
    {
        if (preg_match('/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/D', $workflowType) !== 1 || strlen($workflowType) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('A workflow type is lowercase words joined by hyphens.');
        }
        if (preg_match('~^' . $workflowType . '(/[A-Za-z0-9-]+)+$~D', $workflowId) !== 1 || strlen($workflowId) > self::MAX_LENGTH) {
            throw new InvalidArgumentException(sprintf('The id of a workflow of the type %1$s is %1$s/ and the ids that name the run.', $workflowType));
        }
        $this->commands->actor();
        $current = $this->tenants->current();
        if (null !== $current && !$current->equals($tenantId)) {
            throw new LogicException(sprintf('A workflow of the tenant %s cannot be started inside the tenant %s.', $tenantId, $current));
        }

        $id = new Ulid();
        $now = new DateTimeImmutable();
        $this->connection->insert('workflow_start', [
            'tenant_id' => $tenantId->toRfc4122(),
            'id' => $id->toRfc4122(),
            'workflow_type' => $workflowType,
            'workflow_id' => $workflowId,
            'task_queue' => $this->taskQueue,
            'input' => array_map(strval(...), array_values($input)),
            'traceparent' => $this->trace->traceparent(),
            'created_at' => $now,
            'next_attempt_at' => $now,
        ], ['input' => Types::JSON, 'created_at' => Types::DATETIMETZ_IMMUTABLE, 'next_attempt_at' => Types::DATETIMETZ_IMMUTABLE]);

        return $id;
    }
}
