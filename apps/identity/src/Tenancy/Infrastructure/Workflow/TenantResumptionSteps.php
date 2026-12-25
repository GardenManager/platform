<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Workflow;

use GardenManager\Identity\Tenancy\Application\Command\EndResumptionCommand;
use GardenManager\Identity\Tenancy\Application\Command\RestoreResumedAccessCommand;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV5;
use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;

/**
 * The activities of TenantResumptionWorkflow, each one command of the identity service for the operator of the cell. Each
 * answers false when the run works on the tenant no more.
 */
#[ActivityInterface(prefix: 'tenant-resumption.')]
final readonly class TenantResumptionSteps
{
    private const string SERVICE = 'identity';

    public function __construct(
        private TenantRunStep $step,
    ) {}

    #[ActivityMethod(name: 'restore-access')]
    public function restoreAccess(Ulid $tenantId, UuidV5 $operatorId, Ulid $run): bool
    {
        return $this->step->run($tenantId, $operatorId, new RestoreResumedAccessCommand(Principal::service(self::SERVICE), $tenantId, $run));
    }

    #[ActivityMethod(name: 'end')]
    public function end(Ulid $tenantId, UuidV5 $operatorId, Ulid $run): bool
    {
        return $this->step->run($tenantId, $operatorId, new EndResumptionCommand(Principal::service(self::SERVICE), $tenantId, $run));
    }
}
