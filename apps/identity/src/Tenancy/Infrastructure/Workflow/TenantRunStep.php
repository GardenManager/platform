<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Workflow;

use GardenManager\Identity\Tenancy\Domain\Exception\TenantNotInRun;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\AuthorizationStoreUnavailable;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Temporal\Activity\TenantStep;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV5;

/**
 * Runs a command as a step of a run of a tenant, which changes nothing once the run works on the tenant no more.
 */
final readonly class TenantRunStep
{
    public function __construct(
        private TenantStep $step,
        private CommandBus $commands,
    ) {}

    /**
     * @return bool false when the run works on the tenant no more
     */
    public function run(Ulid $tenantId, UuidV5 $userId, Command $command): bool
    {
        return $this->step->run($tenantId, $userId, function () use ($command): bool {
            try {
                $this->commands->dispatch($command);
            } catch (TenantNotInRun) {
                return false;
            } catch (OpenFgaUnavailable $unavailable) {
                throw new AuthorizationStoreUnavailable($unavailable);
            }

            return true;
        });
    }
}
