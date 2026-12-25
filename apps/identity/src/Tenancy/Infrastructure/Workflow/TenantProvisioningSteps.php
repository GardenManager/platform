<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Workflow;

use GardenManager\Identity\Tenancy\Application\Command\ActivateTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\CreateDefaultRolesCommand;
use GardenManager\Identity\Tenancy\Application\Command\CreateTenantOwnerCommand;
use GardenManager\Identity\Tenancy\Application\Command\FailTenantProvisioningCommand;
use GardenManager\Identity\Tenancy\Application\Command\GrantTenantAccessCommand;
use GardenManager\Identity\Tenancy\Application\Command\RemoveDefaultRolesCommand;
use GardenManager\Identity\Tenancy\Application\Command\RevokeTenantAccessCommand;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantNotProvisioning;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\AuthorizationStoreUnavailable;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Temporal\Activity\TenantStep;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV5;
use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;

/**
 * The activities of TenantProvisioningWorkflow, each one command of the identity service for the founder. Every one may
 * run again after it did its work.
 */
#[ActivityInterface(prefix: 'tenant-provisioning.')]
final readonly class TenantProvisioningSteps
{
    private const string SERVICE = 'identity';

    public function __construct(
        private TenantStep $step,
        private CommandBus $commands,
    ) {}

    /**
     * @return bool false when this run does not provision the tenant, as one that came again after Temporal forgot it
     */
    #[ActivityMethod(name: 'create-owner')]
    public function createOwner(string $tenantId, string $founderId, string $run): bool
    {
        $tenant = Ulid::fromString($tenantId);

        return $this->step->run($tenant, new UuidV5($founderId), function () use ($tenant, $run): bool {
            try {
                $this->commands->dispatch(new CreateTenantOwnerCommand(Principal::service(self::SERVICE), $tenant, Ulid::fromString($run)));
            } catch (TenantNotProvisioning) {
                return false;
            }

            return true;
        });
    }

    /**
     * Writes the access of every row the tenant has so far, so it runs once for the owner and once for the roles.
     *
     * @return string the id of the tenant, as every activity below answers
     */
    #[ActivityMethod(name: 'grant-access')]
    public function grantAccess(string $tenantId, string $founderId, string $run): string
    {
        return $this->run($tenantId, $founderId, $run, GrantTenantAccessCommand::class);
    }

    #[ActivityMethod(name: 'create-default-roles')]
    public function createDefaultRoles(string $tenantId, string $founderId, string $run): string
    {
        return $this->run($tenantId, $founderId, $run, CreateDefaultRolesCommand::class);
    }

    #[ActivityMethod(name: 'activate')]
    public function activate(string $tenantId, string $founderId, string $run): string
    {
        return $this->run($tenantId, $founderId, $run, ActivateTenantCommand::class);
    }

    #[ActivityMethod(name: 'remove-default-roles')]
    public function removeDefaultRoles(string $tenantId, string $founderId, string $run): string
    {
        return $this->run($tenantId, $founderId, $run, RemoveDefaultRolesCommand::class);
    }

    #[ActivityMethod(name: 'revoke-access')]
    public function revokeAccess(string $tenantId, string $founderId, string $run): string
    {
        return $this->run($tenantId, $founderId, $run, RevokeTenantAccessCommand::class);
    }

    #[ActivityMethod(name: 'fail')]
    public function fail(string $tenantId, string $founderId, string $run): string
    {
        return $this->run($tenantId, $founderId, $run, FailTenantProvisioningCommand::class);
    }

    /**
     * @param class-string<GrantTenantAccessCommand|CreateDefaultRolesCommand|ActivateTenantCommand|RemoveDefaultRolesCommand|RevokeTenantAccessCommand|FailTenantProvisioningCommand> $command
     */
    private function run(string $tenantId, string $founderId, string $run, string $command): string
    {
        $tenant = Ulid::fromString($tenantId);
        $this->step->run($tenant, new UuidV5($founderId), function () use ($command, $tenant, $run): void {
            try {
                $this->commands->dispatch(new $command(Principal::service(self::SERVICE), $tenant, Ulid::fromString($run)));
            } catch (OpenFgaUnavailable $unavailable) {
                throw new AuthorizationStoreUnavailable($unavailable);
            }
        });

        return $tenantId;
    }
}
