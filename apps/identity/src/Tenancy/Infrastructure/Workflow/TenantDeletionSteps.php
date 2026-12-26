<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Workflow;

use GardenManager\Identity\Tenancy\Application\Command\CancelTenantDeletionCommand;
use GardenManager\Identity\Tenancy\Application\Command\EndTenantAccessCommand;
use GardenManager\Identity\Tenancy\Application\Command\RemovePersonalOrganizationCommand;
use GardenManager\Identity\Tenancy\Application\Command\RemoveTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\RemoveTenantDataCommand;
use GardenManager\Identity\Tenancy\Application\Query\TenantHoldsDataQuery;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantNotInRun;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\AuthorizationStoreUnavailable;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Temporal\Activity\CellStep;
use GardenManager\Platform\Temporal\Activity\TenantStep;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV5;
use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;

/**
 * The activities of TenantDeletionWorkflow in identity, each one command of the service for the user who asked for the
 * deletion.
 */
#[ActivityInterface(prefix: 'tenant-deletion.')]
final readonly class TenantDeletionSteps
{
    private const string SERVICE = 'identity';

    public function __construct(
        private TenantRunStep $runStep,
        private TenantStep $step,
        private CellStep $cellStep,
        private CommandBus $commands,
        private QueryBus $queries,
    ) {}

    /**
     * @return bool false when the run works on the tenant no more, as each step below answers
     */
    #[ActivityMethod(name: 'delete-access')]
    public function deleteAccess(Ulid $tenantId, UuidV5 $userId, Ulid $run): bool
    {
        return $this->runStep->run($tenantId, $userId, new EndTenantAccessCommand(Principal::service(self::SERVICE), $tenantId, $run));
    }

    /**
     * @return bool whether the tenant has its status and access back; false also once the deletion passed the point of no
     *              return
     */
    #[ActivityMethod(name: 'cancel')]
    public function cancel(Ulid $tenantId, UuidV5 $userId, Ulid $run): bool
    {
        return $this->runStep->run($tenantId, $userId, new CancelTenantDeletionCommand(Principal::service(self::SERVICE), $tenantId, $userId, $run));
    }

    /**
     * Removes one batch of the data, so that a large tenant is removed in transactions of a bounded size.
     */
    #[ActivityMethod(name: 'remove-data')]
    public function removeData(Ulid $tenantId, UuidV5 $userId, Ulid $run): DeletionProgress
    {
        return $this->step->run($tenantId, $userId, function () use ($tenantId, $run): DeletionProgress {
            $principal = Principal::service(self::SERVICE);
            try {
                $this->commands->dispatch(new RemoveTenantDataCommand($principal, $tenantId, $run));
            } catch (TenantNotInRun) {
                return DeletionProgress::Replaced;
            }

            return $this->queries->ask(new TenantHoldsDataQuery($principal, $tenantId)) ? DeletionProgress::More : DeletionProgress::Done;
        });
    }

    /**
     * @return bool true also when the tenant is gone already
     */
    #[ActivityMethod(name: 'remove-tenant')]
    public function removeTenant(Ulid $tenantId, UuidV5 $userId, Ulid $run): bool
    {
        return $this->runStep->run($tenantId, $userId, new RemoveTenantCommand(Principal::service(self::SERVICE), $tenantId, $run));
    }

    /**
     * The tenant is gone, so this runs outside it, and another attempt finds nothing to remove.
     *
     * @return Ulid the id of the tenant
     */
    #[ActivityMethod(name: 'remove-organization')]
    public function removeOrganization(Ulid $tenantId, Ulid $organizationId, UuidV5 $userId): Ulid
    {
        return $this->cellStep->run($userId, function () use ($tenantId, $organizationId): Ulid {
            try {
                $this->commands->dispatch(new RemovePersonalOrganizationCommand(Principal::service(self::SERVICE), $tenantId, $organizationId));
            } catch (OpenFgaUnavailable $unavailable) {
                throw new AuthorizationStoreUnavailable($unavailable);
            }

            return $tenantId;
        });
    }
}
