<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Workflow;

use GardenManager\Identity\Tenancy\Application\Command\DeleteSuspendedAccessCommand;
use GardenManager\Identity\Tenancy\Application\Command\EndSuspensionCommand;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV5;
use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;

/**
 * The activities of TenantSuspensionWorkflow, each one command of the identity service for the operator of the cell. Each
 * answers false when the run works on the tenant no more.
 */
#[ActivityInterface(prefix: 'tenant-suspension.')]
final readonly class TenantSuspensionSteps
{
    private const string SERVICE = 'identity';

    public function __construct(
        private TenantRunStep $step,
    ) {}

    #[ActivityMethod(name: 'delete-access')]
    public function deleteAccess(Ulid $tenantId, UuidV5 $operatorId, Ulid $run): bool
    {
        return $this->step->run($tenantId, $operatorId, new DeleteSuspendedAccessCommand(Principal::service(self::SERVICE), $tenantId, $run));
    }

    #[ActivityMethod(name: 'end')]
    public function end(Ulid $tenantId, UuidV5 $operatorId, Ulid $run): bool
    {
        return $this->step->run($tenantId, $operatorId, new EndSuspensionCommand(Principal::service(self::SERVICE), $tenantId, $run));
    }
}
